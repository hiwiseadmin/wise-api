<?php
declare(strict_types=1);

/**
 * wise-api PHPUnit 测试引导文件
 *
 * 加载 Composer 自动加载与 ThinkPHP 框架 helper，并初始化最小 App 容器，
 * 使响应包装器、中间件等单元测试可直接使用 think\App / think\Request / json()。
 */

$projectAutoload = __DIR__ . '/../../../../vendor/autoload.php';
if (is_file($projectAutoload)) {
    require_once $projectAutoload;
}

$frameworkHelper = __DIR__ . '/../../../../vendor/topthink/framework/src/helper.php';
if (is_file($frameworkHelper)) {
    require_once $frameworkHelper;
}

if (class_exists(\think\App::class)) {
    $testApp = new \think\App(dirname(__DIR__));
}

spl_autoload_register(function (string $class): void {
    $prefix = 'wise\\api\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $relative = substr($class, strlen($prefix));
    if (str_starts_with($relative, 'test\\')) {
        $file = __DIR__ . '/' . str_replace('\\', '/', substr($relative, str_starts_with($relative, 'test\\') ? strlen('test\\') : 0)) . '.php';
    } else {
        $file = __DIR__ . '/../src/' . str_replace('\\', '/', $relative) . '.php';
    }
    if (is_file($file)) {
        require_once $file;
    }
});
