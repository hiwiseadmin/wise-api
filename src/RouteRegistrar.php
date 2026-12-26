<?php

declare(strict_types=1);

namespace wise\api;

use think\facade\Route;
use wise\api\controller\EncryptController;
use wise\api\debug\DebugPanel;
use wise\support\router\RouteRegistrar as BaseRouteRegistrar;

/**
 * WiseApi 路由注册器（配置驱动）
 *
 * 继承 \wise\support\router\RouteRegistrar，由 ApiServiceProvider::boot() 调用 register()：
 *
 *  - debug  分组：全局调试面板 / 健康检查（仅 Debug 模式注册）
 *      GET /__debug_api、GET /__health
 *  - encrypt 分组：前缀 api 触发应用归属嗅探，投递到 api 应用（ROUTE_API），
 *    在 app/api 内以相对前缀 '' 落地，实际 URL 为 /api/encrypt/*
 *      GET  /api/encrypt/public-key、POST /api/encrypt/handshake
 *
 * 前缀 / 开关 / 中间件统一在 config/wise-api.php 的 web 节配置；
 * 非 WiseAdmin 宿主由基类 registerRoutes() 统一跳过。
 */
class RouteRegistrar extends BaseRouteRegistrar
{
    protected string $configKey = 'wise-api';

    protected function define(array $config): void
    {
        if (app()->isDebug()) {
            $this->group('debug', function (): void {
                Route::get('__debug_api', function (DebugPanel $panel) {
                    return json([
                        'code' => 0,
                        'msg'  => 'ok',
                        'data' => $panel->getLastSnapshot(),
                    ]);
                });

                Route::get('__health', function () {
                    return json([
                        'code' => 0,
                        'msg'  => 'ok',
                        'data' => [
                            'service' => 'wise-api',
                            'time'    => date('c'),
                            'debug'   => app()->isDebug(),
                        ],
                    ]);
                });
            });
        }

        $this->group('encrypt', function (): void {
            Route::get('encrypt/public-key', EncryptController::class . '@publicKey');
            Route::post('encrypt/handshake', EncryptController::class . '@handshake');
        });
    }
}
