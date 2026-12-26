<?php
declare(strict_types=1);

namespace wise\api\test;

use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use think\App;
use wise\api\ApiController;
use wise\api\dispatcher\LogDispatcher;
use wise\api\dto\ApiLog;
use wise\api\encrypt\Cipher;
use wise\api\encrypt\KeyManager;
use wise\api\middleware\ApiLogMiddleware;
use wise\api\middleware\ApiVersionMiddleware;
use wise\api\middleware\BodySizeLimitMiddleware;
use wise\api\middleware\CompressionMiddleware;
use wise\api\middleware\IpWhitelistMiddleware;
use wise\api\middleware\SignVerifyMiddleware;
use wise\api\middleware\PayloadEncryptMiddleware;
use wise\api\response\ResponseWrapper;
use wise\api\sign\SignVerifier;

/**
 * 发布审核回归测试
 */
class ReleaseAuditRegressionTest extends TestCase
{
    private App $app;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app = app();
    }

    private function setWiseApiConfig(array $config): void
    {
        $this->app->config->set($config, 'wise-api');
    }

    private function logger(): LoggerInterface
    {
        return new class extends AbstractLogger {
            public function log($level, $message, array $context = []): void
            {
            }
        };
    }

    public function testKeyManagerIsLazyAndDoesNotThrowOnConstruct(): void
    {
        $km = new KeyManager([
            'keys' => [
                'active_key_id' => 'kid-001',
                'key_pairs' => ['kid-001' => ['private_key' => '', 'public_key' => '']],
            ],
        ]);
        $this->assertInstanceOf(KeyManager::class, $km);

        $this->expectException(\RuntimeException::class);
        $km->getActivePublicKey();
    }

    public function testPayloadEncryptEncryptResponseAcceptsArrayHeaders(): void
    {
        $middleware = new PayloadEncryptMiddleware(
            $this->app,
            new Cipher(),
            new KeyManager(['keys' => ['active_key_id' => 'kid-001', 'key_pairs' => []]]),
            new ResponseWrapper($this->app)
        );

        $response = json(['code' => 0, 'msg' => 'ok', 'data' => ['x' => 1]]);
        $method = new \ReflectionMethod($middleware, 'encryptResponse');
        $method->setAccessible(true);

        $encrypted = $method->invoke($middleware, $response, str_repeat('k', 32));
        $payload = json_decode((string) $encrypted->getContent(), true);

        $this->assertIsArray($payload);
        $this->assertArrayHasKey('_enc', $payload);
        $this->assertSame('true', $encrypted->getHeader('X-Encrypted'));
        $this->assertSame(200, $encrypted->getCode());
    }

    public function testApiVersionMiddlewareSetsHeadersAndGoneEnvelope(): void
    {
        $this->setWiseApiConfig(['version' => [
            'enable' => true,
            'strategy' => 'uri',
            'supported' => ['v1', 'v2'],
            'default' => 'v1',
            'deprecated' => [],
        ]]);

        $middleware = new ApiVersionMiddleware($this->app);
        $request = new StubRequest([], [], [], '', '/api/v1/users');
        $response = $middleware->handle($request, fn() => json(['code' => 0]));

        $this->assertSame('v1', $response->getHeader('X-API-Version'));

        $this->setWiseApiConfig(['version' => [
            'enable' => true,
            'strategy' => 'uri',
            'supported' => ['v1', 'v2'],
            'default' => 'v1',
            'deprecated' => [
                'v1' => ['sunset' => '2020-01-01', 'message' => 'expired'],
            ],
        ]]);

        $middleware2 = new ApiVersionMiddleware($this->app);
        $gone = $middleware2->handle($request, fn() => json(['code' => 0]));
        $this->assertSame(410, $gone->getCode());
        $this->assertSame('v1', $gone->getHeader('X-API-Version'));
        $this->assertSame('true', $gone->getHeader('X-API-Deprecated'));
        $data = json_decode((string) $gone->getContent(), true);
        $this->assertSame(4101, $data['code'] ?? null);
    }

    public function testBodySizeLimitMiddlewareReadsConfig(): void
    {
        $this->setWiseApiConfig(['body_size_limit' => ['enable' => true, 'max_bytes' => 10]]);
        $middleware = new BodySizeLimitMiddleware(new ResponseWrapper($this->app), $this->app);

        $called = false;
        $request = new StubRequest(['content-length' => '100']);
        $response = $middleware->handle($request, function () use (&$called) {
            $called = true;
            return json(['code' => 0]);
        });

        $this->assertFalse($called);
        $this->assertSame(413, $response->getCode());

        $this->setWiseApiConfig(['body_size_limit' => ['enable' => false, 'max_bytes' => 10]]);
        $called = false;
        $response2 = $middleware->handle($request, function () use (&$called) {
            $called = true;
            return json(['code' => 0]);
        });
        $this->assertTrue($called);
        $this->assertSame(200, $response2->getCode());
    }

    public function testApiLogMiddlewareMasksBodyAndQuery(): void
    {
        $this->setWiseApiConfig(['logger' => [
            'max_body_length' => 1024,
            'sensitive_body_keys' => ['password', 'token'],
            'log_request_headers' => false,
            'log_response_headers' => false,
            'log_response_body' => false,
            'default_channel' => 'api',
        ]]);

        $middleware = new ApiLogMiddleware($this->app, new LogDispatcher($this->logger()));
        $request = new StubRequest(
            [],
            ['token' => 'query-secret', 'q' => 'hello'],
            ['password' => 'post-secret'],
            json_encode(['password' => 'body-secret', 'nested' => ['token' => 'nested-secret', 'name' => 'ok']])
        );

        $method = new \ReflectionMethod($middleware, 'buildApiLog');
        $method->setAccessible(true);
        $log = $method->invoke($middleware, $request, json(['code' => 0]), 12);

        $this->assertStringContainsString('***', (string) $log->getRequestBody());
        $this->assertStringNotContainsString('body-secret', (string) $log->getRequestBody());
        $this->assertStringNotContainsString('nested-secret', (string) $log->getRequestBody());

        $query = $log->getRequestQuery();
        $this->assertIsArray($query);
        $this->assertSame('***', $query['token'] ?? null);
        $this->assertSame('hello', $query['q'] ?? null);
        $this->assertArrayNotHasKey('password', $query);
    }

    public function testSignVerifyMiddlewareFailsClosedAndAcceptsValidSign(): void
    {
        $verifier = new SignVerifier();
        $this->setWiseApiConfig(['sign' => [
            'enable' => true,
            'algorithm' => 'sha256',
            'secret' => '',
            'timestamp_ttl' => 300,
            'enable_nonce' => false,
            'excludes' => ['sign'],
            'app_key_field' => 'app_key',
        ]]);

        $middleware = new SignVerifyMiddleware($this->app, $verifier, new ResponseWrapper($this->app));
        $request = new StubRequest([], ['timestamp' => time()]);
        $response = $middleware->handle($request, fn() => json(['code' => 0]));
        $this->assertSame(1500, json_decode((string) $response->getContent(), true)['code'] ?? null);

        $secret = 'correct-secret';
        $this->setWiseApiConfig(['sign' => [
            'enable' => true,
            'algorithm' => 'sha256',
            'secret' => $secret,
            'timestamp_ttl' => 300,
            'enable_nonce' => false,
            'excludes' => ['sign'],
            'app_key_field' => 'app_key',
        ]]);
        $params = ['app_key' => 'demo', 'timestamp' => time(), 'foo' => 'bar'];
        $params['sign'] = $verifier->sign($params, $secret);
        $request2 = new StubRequest([], $params);

        $called = false;
        $response2 = $middleware->handle($request2, function () use (&$called) {
            $called = true;
            return json(['code' => 0, 'msg' => 'ok']);
        });
        $this->assertTrue($called);
        $this->assertSame(200, $response2->getCode());
    }

    public function testSignVerifierSplitsTimestampAndNonce(): void
    {
        $verifier = new SignVerifier();
        $this->assertFalse($verifier->verifyTimestamp(time() - 1000, 300)['ok']);
        $this->assertTrue($verifier->verifyTimestamp(time(), 300)['ok']);
        $this->assertSame('missing nonce', $verifier->consumeNonce(null, 300)['reason'] ?? null);
        $this->assertSame('missing nonce', $verifier->consumeNonce('', 300)['reason'] ?? null);
    }

    public function testApiControllerLazilyExposesRequestProperty(): void
    {
        $stub = new StubRequest();
        $this->app->instance('request', $stub);

        $controller = new class extends ApiController {
            public function requestForTest(): \think\Request
            {
                return $this->request;
            }
        };

        $this->assertSame($stub, $controller->requestForTest());
    }

    public function testPreviewTemplateEscapesStoredFields(): void
    {
        $template = (string) file_get_contents(__DIR__ . '/../view/admin/api_log/preview.html');
        $this->assertGreaterThanOrEqual(6, substr_count($template, '{:htmlspecialchars('));
        $this->assertStringNotContainsString('{:json_encode($apiLog.', $template);
    }

    public function testIpWhitelistSupportsIpv6AndBounds(): void
    {
        $middleware = new IpWhitelistMiddleware($this->app, new ResponseWrapper($this->app));
        $method = new \ReflectionMethod($middleware, 'cidrMatch');
        $method->setAccessible(true);

        $this->assertTrue($method->invoke($middleware, '2001:db8::1', '2001:db8::/32'));
        $this->assertFalse($method->invoke($middleware, '2001:db9::1', '2001:db8::/32'));
        $this->assertTrue($method->invoke($middleware, '192.168.1.5', '192.168.1.0/24'));
        $this->assertFalse($method->invoke($middleware, '192.168.1.5', '192.168.1.0/33'));
    }

    public function testCompressionRespectsAcceptEncodingWeights(): void
    {
        $middleware = new CompressionMiddleware(null);
        $method = new \ReflectionMethod($middleware, 'acceptsEncoding');
        $method->setAccessible(true);

        $this->assertTrue($method->invoke($middleware, 'br, gzip;q=0.5', 'gzip'));
        $this->assertFalse($method->invoke($middleware, 'gzip;q=0', 'gzip'));
        $this->assertTrue($method->invoke($middleware, '*;q=0.5', 'br'));
        $this->assertFalse($method->invoke($middleware, 'identity', 'gzip'));
    }
}

/**
 * 测试用 Request 替身
 */
class StubRequest extends \think\Request
{
    public $encrypt_decrypted_json = null;
    public $wise_user = null;
    public $trace_id = '';
    public $userId = '';

    /**
     * @param array<string,string> $headers
     * @param array<string,mixed>  $query
     * @param array<string,mixed>  $postData
     */
    public function __construct(
        private array $stubHeaders = [],
        private array $query = [],
        private array $postData = [],
        private string $stubContent = '',
        private string $stubPath = '/api/test',
        private string $httpMethod = 'GET',
        private string $mime = 'application/json'
    ) {
        parent::__construct();
    }

    public function header(string $name = '', ?string $default = null)
    {
        if ($name === '') {
            return array_merge(['content-type' => $this->mime], $this->stubHeaders);
        }
        return $this->stubHeaders[strtolower($name)] ?? $default;
    }

    public function get(string|array|bool $name = '', $default = null, string|array|null $filter = '')
    {
        if ($name === '' || $name === true) {
            return $this->query;
        }
        if (is_array($name)) {
            return array_intersect_key($this->query, array_flip($name));
        }
        return $this->query[$name] ?? $default;
    }

    public function post(string|array|bool $name = '', $default = null, string|array|null $filter = '')
    {
        if ($name === '' || $name === true) {
            return $this->postData;
        }
        if (is_array($name)) {
            return array_intersect_key($this->postData, array_flip($name));
        }
        return $this->postData[$name] ?? $default;
    }

    public function param($name = '', $default = null, string|array|null $filter = '')
    {
        $all = array_merge($this->query, $this->postData);
        if ($name === '') {
            return $all;
        }
        return $all[$name] ?? $default;
    }

    public function pathinfo(): string
    {
        return $this->stubPath;
    }

    public function method(bool $origin = false): string
    {
        return $this->httpMethod;
    }

    public function ip(): string
    {
        return '127.0.0.1';
    }

    public function contentType(): string
    {
        return $this->mime;
    }

    public function getContent(): string
    {
        return $this->stubContent;
    }

    public function url(bool $complete = false): string
    {
        return 'http://localhost' . $this->stubPath;
    }

    public function rule()
    {
        return null;
    }

    public function cookie(string $name = '', $default = null, string|array|null $filter = '')
    {
        return $default;
    }
}
