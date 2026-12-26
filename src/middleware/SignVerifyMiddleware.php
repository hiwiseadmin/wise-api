<?php
declare(strict_types=1);

namespace wise\api\middleware;

use Closure;
use think\App;
use think\Request;
use think\Response;
use wise\api\debug\DebugPanel;
use wise\api\response\ErrorCode;
use wise\api\response\ResponseWrapper;
use wise\api\sign\SignVerifier;
use wise\api\traits\HasDebugSupport;

/**
 * 签名验证中间件
 *
 * 默认从 query/header 读取所有参数（含 GET/POST），计算 HMAC-SHA256 签名后
 * 与请求中的 sign 字段比对。同时强制 timestamp 防重放，启用时要求 nonce 防重放。
 *
 * 关闭：在 config('wise-api.sign.enable') = false
 *
 * 签名密钥未配置或仍为默认占位值时直接拒绝请求（fail-closed）。
 *
 * @package wise\api\middleware
 */
class SignVerifyMiddleware
{
    use HasDebugSupport;
    /**
     * 默认签名密钥值（旧版配置默认占位，仍用于识别并拒绝）
     */
    private const DEFAULT_SIGN_SECRET = 'please-change-me-in-production-sign-secret!';

    public function __construct(
        protected App $app,
        protected SignVerifier $verifier,
        protected ResponseWrapper $wrapper,
        protected ?DebugPanel $debugPanel = null
    ) {
    }

    public function handle(Request $request, Closure $next): Response
    {
        $config = $this->app->config->get('wise-api.sign', []);
        if (!($config['enable'] ?? true)) {
            return $next($request);
        }

        $decryptedJson = $request->{PayloadEncryptMiddleware::ATTR_DECRYPTED_JSON} ?? null;
        if (is_string($decryptedJson) && $decryptedJson !== '') {
            $decrypted = json_decode($decryptedJson, true);
            $params = is_array($decrypted)
                ? array_merge($request->get(), $decrypted)
                : array_merge($request->get(), $request->post());
        } else {
            $decryptedJson = null;
            $params = array_merge($request->get(), $request->post());
            $contentType = $request->contentType();
            if ($contentType && stripos($contentType, 'application/json') !== false) {
                $json = json_decode($request->getContent(), true);
                if (is_array($json)) {
                    $params = array_merge($params, $json);
                }
            }
        }
        $secret = (string) ($config['secret'] ?? '');
        $algo   = (string) ($config['algorithm'] ?? 'sha256');
        $excludes = array_merge($config['excludes'] ?? ['sign'], [$config['app_key_field'] ?? 'app_key']);

        if (!empty($config['sign_body'])) {
            $contentType = $request->contentType();
            $rawBody = $decryptedJson ?? $request->getContent();
            if ($rawBody !== '') {
                $isJsonBody = $contentType && stripos($contentType, 'application/json') !== false;
                $isXmlBody  = $contentType && (
                    stripos($contentType, 'application/xml') !== false ||
                    stripos($contentType, 'text/xml') !== false
                );
                if ($isJsonBody || $isXmlBody) {
                    $hashAlgo = (string) ($config['sign_body_algo'] ?? 'md5');
                    $params['body_hash'] = hash($hashAlgo, $rawBody);
                }
            }
        }

        if ($secret === '' || $secret === self::DEFAULT_SIGN_SECRET) {
            $this->debugRecord($this->debugPanel, 'sign', ['reason' => 'sign secret not configured']);
            $response = $this->wrapper->error(
                '签名密钥未配置或仍为默认值，请设置 JWT_SIGN_SECRET',
                [],
                ErrorCode::SERVER_ERROR
            );
            $this->debugAttach($this->debugPanel, $response);
            return $response;
        }

        $timestamp = (int) ($params['timestamp'] ?? 0);
        $nonce     = $params['nonce'] ?? null;
        $tolerance = (int) ($config['timestamp_ttl'] ?? 300);
        $checkNonce = (bool) ($config['enable_nonce'] ?? true);

        $ts = $this->verifier->verifyTimestamp($timestamp, $tolerance);
        if (!$ts['ok']) {
            $response = $this->wrapper->error('签名校验失败：' . $ts['reason'], [], ErrorCode::SIGN_TIMESTAMP_BAD);
            $this->debugRecord($this->debugPanel, 'sign', ['reason' => $ts['reason']]);
            $this->debugAttach($this->debugPanel, $response);
            return $response;
        }

        $verifyResult = $this->verifier->verify($params, $secret, $algo, $excludes);

        $this->debugRecord($this->debugPanel, 'sign', [
            'params_count' => count($params),
            'algorithm'    => $algo,
            'ok'           => $verifyResult['ok'],
            'reason'       => $verifyResult['reason'] ?? null,
        ]);

        if (!$verifyResult['ok']) {
            $response = $this->wrapper->error(
                '签名校验失败：' . ($verifyResult['reason'] ?? 'unknown'),
                [],
                ErrorCode::SIGN_INVALID
            );
            $this->debugAttach($this->debugPanel, $response);
            return $response;
        }

        if ($checkNonce) {
            $nr = $this->verifier->consumeNonce(is_string($nonce) ? $nonce : null, $tolerance);
            if (!$nr['ok']) {
                $errCode = ($nr['reason'] ?? '') === 'nonce reused'
                    ? ErrorCode::SIGN_NONCE_REUSED
                    : ErrorCode::SIGN_TIMESTAMP_BAD;
                $response = $this->wrapper->error('签名校验失败：' . ($nr['reason'] ?? 'nonce invalid'), [], $errCode);
                $this->debugRecord($this->debugPanel, 'sign', ['reason' => $nr['reason'] ?? 'nonce invalid']);
                $this->debugAttach($this->debugPanel, $response);
                return $response;
            }
        }

        return $next($request);
    }
}
