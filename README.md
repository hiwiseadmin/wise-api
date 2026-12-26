# wiseadmin/wise-api

> 适用：WiseAdmin 1.0+ / PHP 8.1+ / ThinkPHP 8.x
> 状态：稳定
> 可独立使用：是 —— 依赖 ThinkPHP 中间件与响应；限流/签名 Nonce/Webhook/会话加密依赖 Redis，传输加密依赖 OpenSSL
> 直接依赖：`topthink/framework`、`wiseadmin/wise-support`、`wiseadmin/wise-jwt`、`psr/log`
> 可选依赖：`topthink/think-queue`、`topthink/think-migration`、`ext-sodium`
> 生态入口：[WiseAdmin 框架](https://www.wiseadmin.top/) · [文档](https://docs.wiseadmin.top/) · Demo：`composer create-project wiseadmin/framework`

> 为 ThinkPHP 8 提供的 API 快速开发工具包：统一响应与错误码、签名校验、限流、JWT 鉴权适配（委托 wise-jwt）、API 日志、传输加密、字段过滤与分页包装、调试面板。

[![PHP](https://img.shields.io/badge/PHP-%3E%3D8.1-blue)](https://www.php.net)
[![ThinkPHP](https://img.shields.io/badge/ThinkPHP-%5E8.0-green)](https://www.thinkphp.cn)
[![License](https://img.shields.io/badge/license-Apache%202.0-brightgreen)](LICENSE)
[![Packagist](https://img.shields.io/badge/packagist-wiseadmin%2Fwise--api-orange)](https://packagist.org/packages/wiseadmin/wise-api)

---

## 特性

| 模块 | 说明 |
|------|------|
| **统一响应** | `ResponseWrapper` 输出 `{code, msg, data, [timestamp, request_id, user_id]}`；`ErrorCode` 枚举内置错误码与 HTTP 映射 |
| **JWT 鉴权** | `JwtAuthMiddleware` 作为 wise-jwt 适配器接入统一响应协议，认证成功后注入 `$request->wise_user`；JWT 签发/校验/续签/黑名单由 `wiseadmin/wise-jwt` 负责 |
| **签名验证** | HMAC-SHA256 + timestamp 防重放；启用时要求 nonce（Redis 原子占用）；支持 JSON/XML Body 签名；未配置密钥时拒绝请求 |
| **接口限流** | `RateLimitCoordinator` 支持令牌桶 / 滑动窗口、分组规则、用户等级（tier）差异化；Redis 不可用时按配置降级 |
| **API 日志** | `ApiLogMiddleware` 记录请求/响应（敏感头、请求体/查询参数递归脱敏）→ 文件 / 数据库 / 队列三种驱动；自带后台「接口日志」页面 |
| **传输加密** | RSA + AES-256-GCM 信封加密（`PayloadEncryptMiddleware`）；可选 X25519 会话密钥模式（Redis 存储） |
| **其他中间件** | 版本识别、废弃通告、请求体大小限制、响应压缩、响应缓存、IP 黑白名单、断路器、TraceId |
| **统一分页 / 字段过滤** | `paginate()` 包装 `{list, total, page, page_size}`；`allowFields()` / `allowFieldsDeep()` / `?fields=` 动态字段过滤 |
| **调试面板** | 仅 Debug 模式启用，收集耗时、内存、限流、签名、SQL 日志（敏感字段脱敏） |

---

## 安装

```bash
composer require wiseadmin/wise-api
```

包通过 `composer.json` 的 `extra.think.services` 自动注册服务提供者。安装后按需发布配置：

```bash
# 或手动复制 vendor/wiseadmin/wise-api/config/wise-api.php 到项目 config/wise-api.php
cp vendor/wiseadmin/wise-api/config/wise-api.php config/wise-api.php
```

### 环境变量

| 变量 | 说明 |
|------|------|
| `JWT_SIGN_SECRET` | 请求签名密钥（`wise-api.sign.secret`）；未配置或仍为旧默认占位值时签名中间件拒绝请求（fail-closed） |
| `JWT_SECRET` | JWT 签名密钥，由 `wiseadmin/wise-jwt` 读取与播种（`config/wise-jwt.php`） |
| `JWT_SECRET_BASE64` / `JWT_SECRET_FILE` | wise-jwt 支持的密钥来源 |
| `API_ENC_KEY_ID` | 活跃传输加密密钥 ID（默认 `kid-001`） |
| `API_ENC_PRIVATE_KEY` / `API_ENC_PUBLIC_KEY` | 传输加密 RSA 密钥（PEM 文本、文件路径或 `file://` 绝对路径） |
| `APP_NAME` | 限流键多应用隔离前缀（`wise-api.rate_limit.app_prefix`，默认 `default`） |

> 通过 WiseAdmin 安装向导安装时，会通过 `envSeeds()` 自动生成 `JWT_SIGN_SECRET` 与 RSA 密钥对（存入 `runtime/keys`，私钥权限 0600，`.env` 中仅保存 `file://` 路径）。

---

## 配置

默认配置位于 `config/wise-api.php`，主要配置段：

| 配置段 | 关键键 | 说明 |
|--------|--------|------|
| `jwt` | `app` | 应用标识（调试面板缓存命名空间等）；JWT 其余配置见 `config/wise-jwt.php` |
| `sign` | `enable` `algorithm` `secret` `timestamp_ttl` `enable_nonce` `excludes` `app_key_field` `sign_body` `sign_body_algo` | 签名验证；`enable_nonce=true` 时请求必须携带非空 `nonce` |
| `rate_limit` | `enable` `algorithm` `key_by` `store` `default` `groups` `http_code` `app_prefix` | 限流；`groups` 支持 `tiers` 用户等级覆盖 |
| `response` | `success_code` `success_msg` `with_timestamp` `with_request_id` | 统一响应包装 |
| `debug` | `enable` `output` `with_sql` `with_header` | 调试面板（仅 `app()->isDebug()` 为 true 时生效） |
| `version` | `enable` `strategy` `supported` `default` `deprecated` `protocol` | API 版本识别与协议版本协商 |
| `compression` | `enable` `min_bytes` `gzip_enabled` `gzip_level` `brotli_enabled` `brotli_level` | 响应压缩（gzencode / brotli） |
| `body_size_limit` | `enable` `max_bytes` | 请求体大小限制（`BodySizeLimitMiddleware` 读取；中间件参数优先） |
| `logger` | `enabled` `default_channel` `default_app_key` `max_body_length` `log_request_headers` `log_response_headers` `log_response_body` `sensitive_headers` `sensitive_body_keys` `skip_routes` `skip_paths` `skip_methods` `auto_create_table` `slow_request` `drivers` | API 日志 |
| `ip_filter` | `enable` `mode` `ips` `redis_enable` `redis_key` | IP 白名单/黑名单（支持 IPv4/IPv6 单 IP 与 CIDR） |
| `webhook` | `enable` `async` `queue` `max_retries` `disable_after_failures` `timeout` `connect_timeout` | Webhook 投递（默认关闭，生产建议 `async=true` 交队列重试） |
| `cache_response` | `enable` `store` `prefix` `default_ttl` `skip_auth` `skip_paths` `groups` | 响应缓存（仅匿名 GET/HEAD 2xx；缓存键含查询参数、身份与内容协商） |
| `encryption` | `enable` `mode` `bind_aad` `keys` `algorithm` `session` `routes` `response` | 传输加密（默认关闭） |
| `web` | `enable` `middleware` `groups` | 包内 HTTP 路由总开关与分组配置 |

---

## 基础用法

### 1. 控制器继承 ApiController

```php
namespace app\api\controller\v1;

use wise\api\ApiController;
use wise\api\middleware\JwtAuthMiddleware;
use wise\api\middleware\RateLimitMiddleware;
use wise\api\middleware\SignVerifyMiddleware;

class UserController extends ApiController
{
    protected $middleware = [
        RateLimitMiddleware::class . ':60,1',
        SignVerifyMiddleware::class,
        JwtAuthMiddleware::class . ':api',
    ];

    public function index()
    {
        $params = $this->validateRequest([
            'page'      => 'integer|egt:1',
            'page_size' => 'integer|between:1,100',
            'keyword'   => 'chs',
        ]);

        $query = \app\model\User::order('id desc');
        if (!empty($params['keyword'])) {
            $query->where('name', 'like', '%' . $params['keyword'] . '%');
        }
        return $this->paginate($query, (int) ($params['page_size'] ?? 15));
    }

    public function read($id)
    {
        $user = \app\model\User::find($id);
        if (!$user) {
            return $this->error('用户不存在', [], 4001);
        }
        $fields = $this->resolveFields(['id', 'name', 'email', 'create_time']);
        return $this->success('', $this->allowFields($fields, $user));
    }

    public function save()
    {
        $params = $this->validateRequest([
            'name'  => 'require|chs|length:2,20',
            'email' => 'require|email',
        ]);
        $user = \app\model\User::create($params);
        return $this->success('创建成功', ['id' => $user->id]);
    }
}
```

> 方法签名与参数顺序：`success(string $msg = '', mixed $data = null, ErrorCode|int $code = 0)`、`error(string $msg = 'error', mixed $data = [], ErrorCode|int $code = ErrorCode::INVALID_PARAM, ?int $httpCode = null)`。

### 2. 当前登录用户

`JwtAuthMiddleware` 认证成功后会注入 `$request->wise_user = ['id' => ..., ...payload]`：

```php
$user = $this->currentUser(); // 优先 auth_user('api')，回退 $request->wise_user
$userId = $user['id'] ?? null;
```

### 3. AJAX 辅助 Trait

`wise\api\traits\BatchTrait`（`batchDelete` / `batchUpdate` / `batchUpdateStatus` / `batchImport`，目前 `batchImport` 支持 CSV，Excel 返回「暂未支持」）与 `wise\api\traits\MockTrait`（仅 Debug 模式 `?mock=1` / `X-Mock-Mode: 1`）可直接 `use` 到控制器；两者访问 `$this->request` 由 `ApiController::__get()` 懒加载提供。

### 4. 手动签名

```php
use wise\api\sign\SignVerifier;

$verifier = new SignVerifier();
$params = [
    'app_key'   => 'demo',
    'timestamp' => time(),
    'nonce'     => bin2hex(random_bytes(8)),
    'foo'       => 'bar',
];
$params['sign'] = $verifier->sign($params, 'your-secret'); // HMAC-SHA256，排除 sign 与 app_key
```

### 5. 限流分组与等级

```php
// config/wise-api.php
'rate_limit' => [
    'default' => ['algorithm' => 'token_bucket', 'capacity' => 60, 'rate' => 1.0],
    'groups'  => [
        '/api/v1/login' => [
            'algorithm' => 'sliding_window',
            'limit'     => 10,
            'window'    => 60,
            'tiers'     => [
                'premium' => ['limit' => 30, 'window' => 60],
            ],
        ],
    ],
],
```

### 6. 响应缓存 / 压缩 / 请求体限制

在中间件栈中按需加入：

```php
protected $middleware = [
    \wise\api\middleware\BodySizeLimitMiddleware::class,             // 读取 wise-api.body_size_limit，或传参 :5242880
    \wise\api\middleware\TraceIdMiddleware::class,
    \wise\api\middleware\ApiLogMiddleware::class,
    \wise\api\middleware\CacheResponseMiddleware::class . ':300',    // 仅匿名 GET/HEAD 2xx 缓存
    \wise\api\middleware\CompressionMiddleware::class,
];
```

---

## JWT 鉴权

JWT 的签发、校验、黑名单、自动续签由 `wiseadmin/wise-jwt` 提供，配置在 `config/wise-jwt.php`。`JwtAuthMiddleware` 是其适配器：

- 缺令牌 → `{code:2000 UNAUTHORIZED}` / HTTP 401
- 令牌过期 → `{code:2002 TOKEN_EXPIRED}` / HTTP 401
- 令牌无效 → `{code:2001 TOKEN_INVALID}` / HTTP 401
- 登录限流 → `{code:3000 RATE_LIMITED}` / HTTP 429（含 `Retry-After`）

```php
use wise\jwt\facade\Jwt;

$token = Jwt::issue($userId, ['role' => 'admin']);
$payload = Jwt::parse($token);
```

---

## 签名验证（SignVerifyMiddleware）

- 参数来源：query + post；`application/json` 请求体自动合并（`PayloadEncryptMiddleware` 解密后的明文优先）。
- 计算规则：排除 `sign` 与 `app_key`（`app_key_field` 可配）→ 按参数名升序 → `k=v&...`（数组/对象 JSON 编码）→ 追加 `&app_secret={secret}` → `hash_hmac($algorithm, ..., $secret)`。
- 校验顺序：timestamp 容差 → 签名比对 → nonce 原子占用（非空，Redis `SET NX EX`）。启用 nonce 时必须提供 `nonce`。
- `sign_body=true` 时对 JSON/XML 明文请求体计算 `body_hash` 参与签名（`sign_body_algo`: `md5` / `sha256`）。
- 密钥为空或等于旧默认占位值时返回 `{code:1500}`（HTTP 500），不再使用弱默认密钥验签。
- 临时关闭：`wise-api.sign.enable=false`。

---

## 传输加密（PayloadEncryptMiddleware）

默认关闭（`wise-api.encryption.enable=false`）。启用前先准备 RSA 密钥对，推荐使用命令：

```bash
php think wise:api:key-rotate --env           # 写入 runtime/keys（私钥 0600）并输出 .env 的 file:// 路径
php think wise:api:key-rotate --write-env     # 自动把 file:// 路径写入 .env（更新 API_ENC_KEY_ID）
php think wise:api:key-rotate --next-id=kid-002 --write-env  # 轮换：输出需新增的 key_pairs 配置片段
php think wise:api:key-rotate --show-current  # 查看当前密钥配置
```

### 信封模式（默认）

客户端每次请求生成一次性 AES-256 密钥，用服务端 RSA 公钥加密后放入信封：

```json
{
  "_enc": {
    "alg": "RSA-OAEP-256",
    "enc": "A256GCM",
    "key_id": "kid-001",
    "encrypted_key": "<base64>",
    "iv": "<base64 12B>",
    "tag": "<base64 16B>",
    "ciphertext": "<base64>"
  }
}
```

- 公钥端点：`GET /api/encrypt/public-key`（需 `encryption.enable=true`，否则返回 2300）。
- 解密成功后明文注入请求属性，`SignVerifyMiddleware` / `ApiController::validateRequest()` 优先读取；响应方向按 `encryption.response.auto_encrypt` 使用同一 AES 密钥加密，并设置 `X-Encrypted: true`。
- `encryption.bind_aad=true` 时 GCM AAD 为 `key_id|method|pathinfo`（协议级改动，客户端需一致实现，默认关闭）。
- `encryption.routes.require` 声明必须加密的路由前缀，未加密请求返回 2300；`routes.exclude` 为严格段前缀排除。
- 注意：受 PHP openssl 扩展限制，`RSA-OAEP-256` 实际使用 OAEP-SHA1 填充参数，两端需使用同一实现（见 `Cipher` 注释）。

### 会话模式（`encryption.mode=session`，可选）

- 握手端点：`POST /api/encrypt/handshake`，请求 `{"client_public_key":"<Base64 32字节 X25519 公钥>"}`，响应 `session_id` / `server_public_key`（Base64 32 字节 X25519 公钥）/ `expires_in` / `algorithm: X25519`。
- 后续请求带请求头 `X-Encrypt-Session: <session_id>`，会话密钥存 Redis（前缀 `encryption.session.prefix`，TTL `encryption.session.ttl`）；需要 `ext-sodium` 与 Redis。
- 服务端与客户端均按 X25519 计算共享密钥后取 `SHA-256(shared)` 作为 AES-256 密钥。

---

## API 日志与后台页面

`ApiLogMiddleware` 采集请求/响应并写入配置的驱动：

- **file**：默认启用，NDJSON 写入 `runtime/api_log/`，按日期分文件、按大小轮转、保留 `max_files`。
- **database**：默认关闭；表名读 `logger.drivers.database.table`（默认 `api_log`），`auto_create_table=true` 时自动建表（MySQL/MariaDB DDL），也可使用包内迁移。
- **queue**：默认关闭，需 `topthink/think-queue`；默认 Job 为 `wise\api\job\ApiLogJob`（写数据库）。

脱敏：`sensitive_headers` 过滤请求/响应头；`sensitive_body_keys` 递归脱敏 JSON 与表单请求体以及 URL 查询参数（先脱敏后截断，受 `max_body_length` 限制）。`LoggerService` 便于业务侧手动写入日志。

后台页面：`/admin/api_log/index`（列表）、`/admin/api_log/preview?id=<log_id>`（详情）、`/admin/api_log/dashboard`（数据分析调用宿主 `LogAnalysisService`）；菜单由 `ApiLogMenuProvider` 声明并挂靠「日志管理」，执行 `php think menu:sync` 同步。`clearLog` / `delete` / `batchDelete` 仅接受 POST（物理删除，不可撤销）。

---

## Webhook

```php
$wh = app(\wise\api\webhook\WebhookManager::class);
$id = $wh->register('order.paid', 'https://example.com/hook', 'sign-secret');
$wh->fire('order.paid', ['order_id' => 123]);
```

- 总开关 `wise-api.webhook.enable`（默认 false）。
- 回调地址仅支持 `http` / `https`。
- `async=true` 时投递进入队列（`queue` 指定队列名，Job 为 `wise\api\job\ApiWebhookJob`），入队失败降级为同步投递；同步模式重试次数收敛为 1 次以避免长阻塞。
- 连续失败达 `disable_after_failures` 自动停用该注册；投递日志保存在缓存（`getLogs($id)`）。

---

## 其他中间件

| 中间件 | 配置/参数 | 说明 |
|--------|-----------|------|
| `TraceIdMiddleware` | 无 | 复用 `RequestContext` 的 request_id，注入 `$request->trace_id`，响应头回传 `X-Request-Id` / `X-Trace-Id` |
| `ApiVersionMiddleware` | `version.strategy/supported/default/deprecated` | 按 uri/header/query/auto 识别版本，写入 `$request->api_version` 并附加 `X-API-Version` 等响应头；不负责按版本自动路由命名空间 |
| `ProtocolVersionMiddleware` | `version.protocol.*` | 按 `X-API-Protocol-Version` 协商协议版本，写入 `$request->protocol_version` 并回显响应头 |
| `DeprecationMiddleware` | `version.deprecated` | 附加废弃/迁移响应头；超过 `sunset` 返回 410 |
| `BodySizeLimitMiddleware` | `body_size_limit.*` 或参数 | 检查 `Content-Length` 与上传文件大小，超限返回 413 |
| `CompressionMiddleware` | `compression.*` | 按 `Accept-Encoding`（支持 q 权重与 `*`）做 brotli / gzip 压缩，跳过 `X-Encrypted` 响应 |
| `CacheResponseMiddleware` | `cache_response.*` 或参数 TTL | 仅缓存匿名 GET/HEAD 的 2xx 响应；携带凭据或 `?cache=0` / `Cache-Control: no-cache` 跳过 |
| `IpWhitelistMiddleware` | `ip_filter.*` | IPv4/IPv6 单 IP 与 CIDR 黑白名单；可开启 Redis 动态列表（`cache->store('redis')`） |
| `CircuitBreakerMiddleware` | 参数 `服务名,失败阈值,冷却秒数` | 基于 wise-support `CircuitBreaker`，打开时返回 503 + `Retry-After` |
| `PayloadEncryptMiddleware` | `encryption.*` | 请求解密与响应加密 |

---

## 调试面板（仅 Debug 模式）

`app()->isDebug() === true` 且 `wise-api.debug.enable=true` 时：

- 响应头附带 `X-Debug-Info`（base64 编码 JSON；敏感字段已脱敏）
- `debug.output=route` 时注册 `GET /__debug_api`，返回当前客户端 IP 指纹对应的最近一次请求快照（限流状态、签名校验结果、耗时、内存、SQL 日志等）

---

## 错误码与 HTTP 映射

`ResponseWrapper::httpCodeFor()` 的实际映射：

| Code | HTTP | 说明 |
|------|------|------|
| 0 | 200 | 成功 |
| 1000 / 1500 | 500 | 未知错误 / 服务器内部错误 |
| 1001 / 1002 | 200 | 参数无效 / 缺少参数（`1003` → 405，`1004` → 404） |
| 2000 / 2001 / 2002 / 2003 | 401 | 未认证 / 令牌无效 / 令牌已过期 / 令牌已刷新 |
| 2100 ~ 2102 | 200 | 签名错误 / 时间戳异常 / Nonce 重复（走 body.code） |
| 2200 / 2201 | 403 | 无权限 / IP 受限 |
| 2300 / 2303 ~ 2308 | 200 | 传输加密业务错误 |
| 2301 / 2302 | 500 | 加密密钥不存在 / 无效 |
| 3000 | 429 | 触发限流 |
| 4000 ~ 4999 | 200 | 业务校验错误（其中 4100 → 404、4101 → 410） |
| 5000 ~ 5999 | 500 | 刷新令牌类错误 |
| 9000 | 500 | 上游错误 |
| 9001 | 503 | 断路器打开 |
| 9002 | 502 | Webhook 投递失败 |

---

## 命令

| 命令 | 说明 |
|------|------|
| `php think wise:api:key-rotate` | 生成 RSA 密钥对并输出 PEM |
| `--env` | 密钥写入 `runtime/keys`（私钥 0600），输出 `.env` 的 `file://` 路径 |
| `--write-env` | 写入密钥文件并自动更新 `.env` |
| `--next-id=<id>` | 指定新密钥 ID（默认按已配置 key_pairs 自动递增） |
| `--bits=2048\|4096` | 指定密钥长度（默认读取 `encryption.algorithm.rsa_key_bits`） |
| `--show-current` | 查看当前密钥配置 |

---

## 依赖关系

- **必需**：`topthink/framework ^8.0`、`psr/log`、`wiseadmin/wise-jwt`、`wiseadmin/wise-support`、`ext-json`、`ext-openssl`、`ext-mbstring`
- **可选（suggest）**：`topthink/think-queue`（异步 API 日志 / Webhook）、`topthink/think-migration`（迁移建表）、`ext-sodium`（会话加密 X25519 协商）
- **运行期外部服务**：Redis（限流原生算法、签名 Nonce、会话加密、Webhook 注册表、调试快照缓存）

## 许可证

Apache-2.0（Apache License 2.0，见 [LICENSE](LICENSE)）
