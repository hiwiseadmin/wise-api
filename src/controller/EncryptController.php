<?php
declare(strict_types=1);

namespace wise\api\controller;

use wise\api\ApiController;
use wise\api\encrypt\EncryptedEnvelope;
use wise\api\encrypt\KeyManager;
use wise\api\encrypt\SessionKeyStore;
use wise\api\response\ErrorCode;

/**
 * 加密密钥分发控制器
 *
 * 提供两个端点：
 *   1. GET /api/encrypt/public-key  — 获取服务端 RSA 公钥（客户端用于信封加密）
 *   2. POST /api/encrypt/handshake  — X25519 密钥协商（会话密钥模式，可选）
 *
 * 安全说明：
 *   - 公钥端点可公开访问（公钥本身就是公开的）
 *   - handshake 端点建议配合 RateLimit 中间件限流
 *   - 密钥信息建议客户端缓存，减少请求频率
 *
 * @package wise\api\controller
 */
class EncryptController extends ApiController
{
    /**
     * 无需鉴权的中间件配置
     * 公钥分发端点不依赖登录状态
     *
     * @var array
     */
    protected $middleware = [];

    /**
     * 提供构造函数注入依赖（供容器使用）
     */
    public function __construct(
        private ?KeyManager $keyManager = null,
        private ?SessionKeyStore $sessionStore = null
    ) {
        parent::__construct();
        $this->keyManager ??= app(KeyManager::class);
        $this->sessionStore ??= app(SessionKeyStore::class);
    }

    /**
     * GET /api/encrypt/public-key
     *
     * 返回当前活跃的 RSA 公钥信息，供客户端加密请求使用。
     *
     * 响应：
     *   {
     *     "code": 0,
     *     "msg": "success",
     *     "data": {
     *       "key_id": "kid-001",
     *       "public_key": "-----BEGIN PUBLIC KEY-----\n...",
     *       "algorithm": "RSA-OAEP-256",
     *       "encryption": "A256GCM"
     *     }
     *   }
     *
     * 客户端使用方式：
     *   1. 请求此端点获取 public_key 和 key_id
     *   2. 生成一次性 AES-256 密钥 + 随机 IV
     *   3. 用 public_key 和 RSA-OAEP-256 加密 AES 密钥
     *   4. 用 AES-256-GCM 加密请求体
     *   5. 组装 _enc 信封发送请求
     *
     * @return \think\response\Json
     */
    public function publicKey(): \think\response\Json
    {
        $config = config('wise-api.encryption', []);

        if (!($config['enable'] ?? false)) {
            return $this->error(
                '传输加密功能未启用',
                ['enable' => false],
                ErrorCode::ENCRYPT_DISABLED
            );
        }

        try {
            $activeKey = $this->keyManager->getActivePublicKey();
        } catch (\RuntimeException $e) {
            \think\facade\Log::error('[wise-api] 加密公钥加载失败: ' . $e->getMessage());
            return $this->error(
                '加密密钥配置异常，请联系管理员',
                [],
                ErrorCode::ENCRYPT_KEY_NOT_FOUND
            );
        }

        return $this->success('', [
            'key_id'     => $activeKey['key_id'],
            'public_key' => $activeKey['public_key'],
            'algorithm'  => $activeKey['algorithm'],
            'encryption' => EncryptedEnvelope::AES_ALG_256GCM,
            'mode'       => $config['mode'] ?? 'envelope',
        ])->header([
            'Cache-Control' => 'public, max-age=3600',
            'ETag'          => '"' . md5($activeKey['public_key']) . '"',
        ]);
    }

    /**
     * POST /api/encrypt/handshake
     *
     * X25519 密钥协商（会话密钥模式）。
     *
     * 请求：
     *   {
     *     "client_public_key": "Base64 编码的 32 字节 X25519 公钥（原始字节）"
     *   }
     *
     * 响应：
     *   {
     *     "code": 0,
     *     "msg": "success",
     *     "data": {
     *       "session_id": "sess_abc123",
     *       "server_public_key": "Base64 编码的服务端 X25519 公钥（原始字节）",
     *       "expires_in": 3600
     *     }
     *   }
     *
     * 后续请求使用 session_id 标识会话（请求头 X-Encrypt-Session），
     * PayloadEncryptMiddleware 会在解密时自动从 Redis 获取共享密钥。
     *
     * 注意：此端点需要配合 session 模式（encryption.mode=session）使用。
     *
     * @return \think\response\Json
     */
    public function handshake(): \think\response\Json
    {
        $config = config('wise-api.encryption', []);

        if (!($config['enable'] ?? false)) {
            return $this->error(
                '传输加密功能未启用',
                [],
                ErrorCode::ENCRYPT_DISABLED
            );
        }

        $mode = $config['mode'] ?? 'envelope';
        if ($mode !== 'session') {
            return $this->error(
                '当前加密模式不支持密钥协商，请使用无状态模式（envelope）',
                ['current_mode' => $mode],
                ErrorCode::ENCRYPT_ALGO_UNSUPPORTED
            );
        }

        if (!function_exists('sodium_crypto_scalarmult')) {
            return $this->error(
                '会话密钥协商需要 ext-sodium 扩展',
                [],
                ErrorCode::ENCRYPT_ALGO_UNSUPPORTED
            );
        }

        $params = $this->validateRequest([
            'client_public_key' => 'require',
        ]);

        $clientPublicKey = (string) $params['client_public_key'];
        $clientPublicKeyRaw = base64_decode($clientPublicKey, true);
        if ($clientPublicKeyRaw === false || strlen($clientPublicKeyRaw) !== 32) {
            return $this->error(
                '客户端公钥格式无效（需 Base64 编码的 32 字节 X25519 公钥）',
                [],
                ErrorCode::ENCRYPT_KEY_INVALID
            );
        }

        try {
            $keyPair = sodium_crypto_box_keypair();
            $serverPublicKey = sodium_crypto_box_publickey($keyPair);
            $serverSecretKey = sodium_crypto_box_secretkey($keyPair);
            $sharedSecret = sodium_crypto_scalarmult($serverSecretKey, $clientPublicKeyRaw);
        } catch (\Throwable $e) {
            \think\facade\Log::warning('[wise-api] 会话密钥协商失败: ' . $e->getMessage());
            return $this->error(
                '密钥协商失败：无法计算共享密钥',
                [],
                ErrorCode::ENCRYPT_DECRYPT_FAILED
            );
        }

        $sessionId = 'sess_' . bin2hex(random_bytes(16));
        $sessionTtl = $config['session']['ttl'] ?? 3600;

        $aesKey = hash('sha256', $sharedSecret, true);

        if (!$this->sessionStore->store($sessionId, $sharedSecret, $aesKey, $sessionTtl)) {
            return $this->error(
                '会话存储失败：Redis 不可用',
                [],
                ErrorCode::ENCRYPT_KEY_INVALID
            );
        }

        return $this->success('', [
            'session_id'        => $sessionId,
            'server_public_key' => base64_encode($serverPublicKey),
            'expires_in'         => $sessionTtl,
            'algorithm'          => 'X25519',
        ]);
    }
}
