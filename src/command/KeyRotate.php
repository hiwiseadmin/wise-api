<?php
declare(strict_types=1);

namespace wise\api\command;

use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;
use wise\api\encrypt\KeyManager;

/**
 * 加密密钥轮换命令
 *
 * 生成新的 RSA 密钥对并输出 .env/配置文件格式。
 * 支持密钥轮换场景：保留旧密钥用于解密，新密钥用于加密。
 *
 * 用法：
 *   php think wise:api:key-rotate                  # 生成新密钥对
 *   php think wise:api:key-rotate --env            # 生成并输出 .env 格式
 *   php think wise:api:key-rotate --bits=4096      # 使用 4096 位密钥
 *   php think wise:api:key-rotate --show-current   # 显示当前密钥配置
 *   php think wise:api:key-rotate --write-env      # 自动写入 .env 文件
 *   php think wise:api:key-rotate --next-id=kid-002  # 指定下一轮密钥 ID
 *
 * 密钥轮换流程：
 *   1. 运行 wise:api:key-rotate --next-id=kid-002 --env
 *   2. 将输出添加到 .env 文件或 wise-api.php 配置
 *   3. 更新 encryption.keys.active_key_id 为 kid-002
 *   4. 保留 kid-001 密钥对用于解密历史数据
 *   5. 72 小时后（过渡期）可删除旧密钥
 *
 * @package wise\api\command
 */
class KeyRotate extends Command
{
    protected function configure(): void
    {
        $this->setName('wise:api:key-rotate')
            ->addOption('bits', 'b', Option::VALUE_REQUIRED, 'RSA 密钥长度（2048/4096，默认取配置 encryption.algorithm.rsa_key_bits）', '')
            ->addOption('env', 'e', Option::VALUE_NONE, '输出 .env 格式')
            ->addOption('next-id', null, Option::VALUE_REQUIRED, '下一轮密钥 ID', '')
            ->addOption('show-current', null, Option::VALUE_NONE, '仅显示当前密钥配置')
            ->addOption('write-env', null, Option::VALUE_NONE, '自动写入 .env 文件')
            ->setDescription('生成加密密钥对或执行密钥轮换')
            ->setHelp(<<<'HELP'
<info>密钥轮换命令</info>

<comment>生成新密钥对：</comment>
  php think wise:api:key-rotate

<comment>生成并输出 .env 格式（密钥写入 runtime/keys，.env 仅保存 file:// 路径）：</comment>
  php think wise:api:key-rotate --env

<comment>生成 4096 位密钥：</comment>
  php think wise:api:key-rotate --bits=4096

<comment>查看当前密钥：</comment>
  php think wise:api:key-rotate --show-current

<comment>自动写入 .env + 轮换（指定新 ID）：</comment>
  php think wise:api:key-rotate --write-env --next-id=kid-002
HELP
            );
    }

    protected function execute(Input $input, Output $output): int
    {
        $showCurrent  = $input->getOption('show-current');
        $bitsOption   = (string) ($input->getOption('bits') ?? '');
        $configBits   = (int) ($this->getEncryptionConfig()['algorithm']['rsa_key_bits'] ?? 2048);
        $bits         = $bitsOption !== '' ? (int) $bitsOption : ($configBits > 0 ? $configBits : 2048);
        $envFormat    = $input->getOption('env');
        $writeEnv     = $input->getOption('write-env');
        $nextId       = $input->getOption('next-id') ?: $this->generateNextKeyId();

        if (!in_array($bits, [2048, 4096], true)) {
            $output->warning("建议使用 2048 或 4096 位，当前: {$bits}");
        }

        if ($showCurrent) {
            $this->showCurrentKeys($output);
            return 0;
        }

        return $this->generateAndOutput($output, $bits, $envFormat, $writeEnv, $nextId);
    }

    /**
     * 显示当前密钥配置
     */
    private function showCurrentKeys(Output $output): void
    {
        $config = $this->getEncryptionConfig();

        $output->info("=== 当前密钥配置 ===");
        $output->writeln("");

        $activeKeyId = $config['keys']['active_key_id'] ?? 'kid-001';
        $keyPairs    = $config['keys']['key_pairs'] ?? [];

        if (empty($keyPairs)) {
            $output->warning("未配置任何密钥对");
            $output->writeln("请运行 php think wise:api:key-rotate 生成密钥对");
            return;
        }

        $output->writeln("<info>活跃密钥 ID:</info> <comment>{$activeKeyId}</comment>");
        $output->writeln("");

        foreach ($keyPairs as $kid => $pairConfig) {
            $marker = ($kid === $activeKeyId) ? ' ★ 活跃' : '';
            $hasPrivate = !empty($pairConfig['private_key'] ?? '');
            $hasPublic  = !empty($pairConfig['public_key'] ?? '');

            $status = $hasPrivate && $hasPublic ? '<info>完整</info>' : '<error>缺失</error>';
            $output->writeln("  <comment>{$kid}</comment> {$status}{$marker}");

            if ($hasPrivate && $hasPublic) {
                $pem = $pairConfig['private_key'];
                if (!str_starts_with($pem, '-----BEGIN')) {
                    $path = $pem;
                    if (str_starts_with($path, 'file://')) {
                        $path = substr($path, 7);
                    }
                    if (file_exists($path)) {
                        $pem = file_get_contents($path);
                    }
                }
                if ($pem && str_starts_with($pem, '-----BEGIN')) {
                    $output->writeln("    指纹: " . md5($pem));
                }
            }
        }

        $output->writeln("");
        $output->comment("提示: 使用 --write-env --next-id={$this->generateNextKeyId()} 进行密钥轮换");
    }

    /**
     * 生成密钥对并输出
     */
    private function generateAndOutput(Output $output, int $bits, bool $envFormat, bool $writeEnv, string $nextId): int
    {
        if (!extension_loaded('openssl')) {
            $output->error('需要 OpenSSL 扩展');
            return 1;
        }

        $output->info("生成 RSA-{$bits} 密钥对...");
        $output->writeln("");

        try {
            $keys = KeyManager::generateKeyPair($bits);
        } catch (\RuntimeException $e) {
            $output->error("密钥生成失败: {$e->getMessage()}");
            return 1;
        }

        $privateKeyPem = $keys['private_key'];
        $publicKeyPem  = $keys['public_key'];

        if ($writeEnv) {
            $refs = $this->writeKeyFiles($output, $nextId, $privateKeyPem, $publicKeyPem);
            if ($refs === null) {
                return 1;
            }
            $this->writeToEnv($output, $nextId, $refs);
            $output->writeln("");
            $this->showKeySummary($output, $nextId);
        } elseif ($envFormat) {
            $refs = $this->writeKeyFiles($output, $nextId, $privateKeyPem, $publicKeyPem);
            if ($refs === null) {
                return 1;
            }
            $this->outputEnvFormat($output, $nextId, $refs);
        } else {
            $this->outputPemFormat($output, $nextId, $privateKeyPem, $publicKeyPem);
        }

        $output->writeln("");
        $output->comment("配置到 wise-api.php 或 .env 文件后，更新 active_key_id 为 '{$nextId}' 即可启用新密钥");
        $output->comment("旧密钥请保留在 key_pairs 中用于解密历史数据（过渡期建议 72 小时）");

        return 0;
    }

    /**
     * 将密钥对写入 runtime/keys（私钥 0600），返回 file:// 引用
     *
     * @return array{private: string, public: string}|null
     */
    private function writeKeyFiles(Output $output, string $keyId, string $privatePem, string $publicPem): ?array
    {
        if (!preg_match('/^[A-Za-z0-9_-]+$/', $keyId)) {
            $output->error("非法密钥 ID: {$keyId}");
            return null;
        }

        try {
            $app = $this->app;
            $dir = rtrim($app->getRootPath(), '/\\') . DIRECTORY_SEPARATOR . 'runtime' . DIRECTORY_SEPARATOR . 'keys';
            if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
                $output->error("无法创建密钥目录: {$dir}");
                return null;
            }

            $privatePath = $dir . DIRECTORY_SEPARATOR . "api-enc-{$keyId}.key";
            $publicPath  = $dir . DIRECTORY_SEPARATOR . "api-enc-{$keyId}.pub";

            if (file_put_contents($privatePath, $privatePem, LOCK_EX) === false) {
                $output->error("写入私钥文件失败: {$privatePath}");
                return null;
            }
            @chmod($privatePath, 0600);

            if (file_put_contents($publicPath, $publicPem, LOCK_EX) === false) {
                $output->error("写入公钥文件失败: {$publicPath}");
                return null;
            }
            @chmod($publicPath, 0644);

            return [
                'private' => 'file://' . str_replace('\\', '/', $privatePath),
                'public'  => 'file://' . str_replace('\\', '/', $publicPath),
            ];
        } catch (\Throwable $e) {
            $output->error('写入密钥文件失败: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * PEM 格式输出
     */
    private function outputPemFormat(Output $output, string $keyId, string $privatePem, string $publicPem): void
    {
        $output->writeln("<info>密钥 ID:</info> <comment>{$keyId}</comment>");
        $output->writeln("");
        $output->writeln("<info>===== 私钥（请妥善保管，勿泄露）=====</info>");
        $output->writeln($privatePem);
        $output->writeln("");
        $output->writeln("<info>===== 公钥（可公开分发）=====</info>");
        $output->writeln($publicPem);
    }

    /**
     * .env 格式输出（仅输出 file:// 路径，不把多行 PEM 写入 .env）
     *
     * @param array{private: string, public: string} $refs
     */
    private function outputEnvFormat(Output $output, string $keyId, array $refs): void
    {
        if ($keyId === 'kid-001') {
            $output->writeln("# === API 传输加密密钥（由 wise:api:key-rotate 生成）===");
            $output->writeln("API_ENC_KEY_ID={$keyId}");
            $output->writeln("API_ENC_PRIVATE_KEY={$refs['private']}");
            $output->writeln("API_ENC_PUBLIC_KEY={$refs['public']}");
        } else {
            $output->writeln("# === 密钥轮换（由 wise:api:key-rotate 生成）===");
            $output->writeln("# 1) .env 中更新：");
            $output->writeln("API_ENC_KEY_ID={$keyId}");
            $output->writeln("# 2) 在 config/wise-api.php 的 encryption.keys.key_pairs 中新增条目：");
            $output->writeln("'{$keyId}' => [");
            $output->writeln("    'private_key' => '{$refs['private']}',");
            $output->writeln("    'public_key'  => '{$refs['public']}',");
            $output->writeln("],");
        }
    }

    /**
     * 写入 .env（密钥文件已落 runtime/keys，.env 仅写入 file:// 路径）
     *
     * @param array{private: string, public: string} $refs
     */
    private function writeToEnv(Output $output, string $keyId, array $refs): void
    {
        $app = $this->app;
        $envPath = $app->getRootPath() . '.env';

        if (!file_exists($envPath)) {
            $output->error(".env 文件不存在: {$envPath}");
            $output->writeln("请手动复制以下配置到 .env:");
            $this->outputEnvFormat($output, $keyId, $refs);
            return;
        }

        $content = file_get_contents($envPath);
        if ($content === false) {
            $output->error("无法读取 .env 文件");
            return;
        }

        if ($keyId === 'kid-001') {
            foreach ([
                'API_ENC_PRIVATE_KEY' => $refs['private'],
                'API_ENC_PUBLIC_KEY'  => $refs['public'],
            ] as $envKey => $value) {
                if (preg_match('/^' . preg_quote($envKey, '/') . '\s*=\s*\S/m', $content)) {
                    $output->warning("{$envKey} 已存在于 .env，跳过写入");
                } else {
                    $content = rtrim($content) . "\n{$envKey}={$value}\n";
                    $output->writeln("<info>✓ {$envKey} 已写入 .env</info>");
                }
            }
        } else {
            $output->writeln("# 请在 config/wise-api.php 的 encryption.keys.key_pairs 中新增条目：");
            $output->writeln("'{$keyId}' => [");
            $output->writeln("    'private_key' => '{$refs['private']}',");
            $output->writeln("    'public_key'  => '{$refs['public']}',");
            $output->writeln("],");
        }

        if (preg_match('/^API_ENC_KEY_ID\s*=\s*.*$/m', $content)) {
            $updated = preg_replace('/^API_ENC_KEY_ID\s*=\s*.*$/m', "API_ENC_KEY_ID={$keyId}", $content);
            $content = is_string($updated) ? $updated : $content;
        } else {
            $content = rtrim($content) . "\nAPI_ENC_KEY_ID={$keyId}\n";
        }

        if (file_put_contents($envPath, $content, LOCK_EX) === false) {
            $output->error("写入 .env 失败，请手动配置");
            return;
        }
        $output->writeln("<info>✓ API_ENC_KEY_ID 已更新为 {$keyId}</info>");
    }

    /**
     * 显示密钥摘要
     */
    private function showKeySummary(Output $output, string $keyId): void
    {
        $config = $this->getEncryptionConfig();
        $algorithm = $config['algorithm']['rsa_alg'] ?? 'RSA-OAEP-256';

        $output->writeln("<info>=== 密钥摘要 ===</info>");
        $output->writeln("  ID:        <comment>{$keyId}</comment>");
        $output->writeln("  算法:      <comment>{$algorithm}</comment>");
        $output->writeln("  下一步:    <comment>在 wise-api.php 中将 active_key_id 改为 '{$keyId}'</comment>");
    }

    /**
     * 获取加密配置
     *
     * @return array
     */
    private function getEncryptionConfig(): array
    {
        try {
            return $this->app->config->get('wise-api.encryption', []);
        } catch (\Throwable $e) {
            return [
                'keys' => ['active_key_id' => 'kid-001', 'key_pairs' => []],
                'algorithm' => ['rsa_alg' => 'RSA-OAEP-256'],
            ];
        }
    }

    /**
     * 生成下一个密钥 ID
     */
    private function generateNextKeyId(): string
    {
        $config = $this->getEncryptionConfig();
        $activeKeyId = (string) ($config['keys']['active_key_id'] ?? 'kid-001');
        $used = array_map('strval', array_keys((array) ($config['keys']['key_pairs'] ?? [])));

        $start = 0;
        if (preg_match('/^kid-(\d+)$/', $activeKeyId, $m)) {
            $start = (int) $m[1];
        }
        foreach ($used as $id) {
            if (preg_match('/^kid-(\d+)$/', $id, $m)) {
                $start = max($start, (int) $m[1]);
            }
        }

        for ($i = $start + 1; $i < 1000; $i++) {
            $candidate = 'kid-' . str_pad((string) $i, 3, '0', STR_PAD_LEFT);
            if (!in_array($candidate, $used, true)) {
                return $candidate;
            }
        }

        return 'kid-' . date('Ymd');
    }
}
