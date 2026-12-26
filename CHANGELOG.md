# Changelog

All notable changes to this project will be documented in this file.

## [Unreleased]

## [1.0.4] - 2026-12-26

### 安全修复
- 后台接口日志详情页对请求头/查询/请求体/响应体/扩展数据统一 HTML 转义，修复存储型 XSS；API 日志先脱敏后截断，并按 URL query 记录 `request_query`，避免 POST/JSON 敏感字段明文入库。
- 调试快照移除待签原串与签名结果，敏感字符串支持 `app_secret=` 等模式脱敏；会话加密密钥协商改为标准 X25519，错误信息不回显内部异常。
- 签名校验调整为先验签后占用 nonce；未配置或仍为旧默认占位值的签名密钥直接拒绝请求。

### 修复
- 响应加密与 API 版本中间件改用 `Response::header(array)` 正确签名，修复运行期 `TypeError`；加密 `KeyManager` 改为延迟加载密钥，默认未启用加密时公钥端点与加密中间件不再因缺少密钥 500。
- 数据库日志驱动、自动建表与 `ApiLogJob` 改用 ThinkPHP 8 `Db::connect()` 并读取 `logger.drivers.database.table`，写入改用 `name()` 以兼容 `db_prefix`，修复带表前缀部署下写表失败的问题。
- `BatchTrait` / `MockTrait` 通过 `ApiController::__get()` 懒加载 `$this->request`；`BodySizeLimitMiddleware` 读取 `body_size_limit` 配置；降级限流器改为读取 `rate_limit.default`。
- `SessionKeyStore::renew()` / `touchLastUsed()` 改用缓存读写与 handler `ttl`；`wise:api:key-rotate` 将密钥写入 `runtime/keys` 并在 `.env` 中使用 `file://` 路径，轮换 ID 自动跳过已占用值。
- `IpWhitelistMiddleware` 支持 IPv4/IPv6 CIDR 并使用 Redis 缓存 store；`CompressionMiddleware` 解析 `Accept-Encoding` 权重与通配符；`DeprecationMiddleware` 版本提取与 `ApiVersionMiddleware` 对齐。

### 变更
- `wise-api.jwt` 仅保留 `app` 应用标识；JWT 配置统一由 `wiseadmin/wise-jwt` 管理（`JWT_SECRET` 由 wise-jwt 播种）。
- `wise-api.sign.secret` 默认值改为空串（未配置时 fail-closed）；`SignVerifier` 默认排除 `sign` 与 `app_key`，与 `SignVerifyMiddleware` 的签名口径一致。
- `FileDriver::flush()` 过期清理改用跨请求标记文件按小时节流；移除未使用的 `encryption.algorithm.aes_alg` / `encryption.session.allow_renew` 配置键。
- `ApiLog` 后台 `delete` / `batchDelete` / `clearLog` 仅接受 POST；菜单补充 `dashboard` 权限按钮。

## [1.0.3] - 2026-11-25

### Added
- Initial release

[1.0.3]: https://github.com/hiwiseadmin/wise-api/releases/tag/v1.0.3

[Unreleased]: https://github.com/hiwiseadmin/wise-api/compare/v1.0.4...HEAD
[1.0.4]: https://github.com/hiwiseadmin/wise-api/releases/tag/v1.0.4
