<?php

declare(strict_types=1);

/**
 * This file is part of FssPHP Framework.
 *
 * @link     https://github.com/xuey490/project
 * @license  https://github.com/xuey490/project/blob/main/LICENSE
 *
 * @Filename: %filename%
 * @Date: 2025-11-24
 * @Developer: xuey863toy
 * @Email: xuey863toy@gmail.com
 */

namespace Framework\Providers;

use Framework\Container\ServiceProviderInterface;
use Framework\Middleware\ContextInitMiddleware;
use Framework\Middleware\CircuitBreakerMiddleware;
use Framework\Middleware\CookieConsentMiddleware;
use Framework\Middleware\CsrfTokenGenerateMiddleware;
use Framework\Middleware\CorsMiddleware;
use Framework\Middleware\CsrfProtectionMiddleware;
use Framework\Middleware\DebugMiddleware;
use Framework\Middleware\IpBlockMiddleware;
use Framework\Middleware\LoginRateLimitMiddleware;
use Framework\Middleware\MethodOverrideMiddleware;
use Framework\Middleware\RateLimitMiddleware;
use Framework\Middleware\RefererCheckMiddleware;
use Framework\Middleware\SecurityHeadersMiddleware;
use Framework\Middleware\XssFilterMiddleware;
use Framework\Security\CsrfTokenManager;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\Reference;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

final class MiddlewaresProvider implements ServiceProviderInterface
{
    // public function __invoke(ContainerConfigurator $configurator): void
    public function register(ContainerConfigurator $configurator): void
    {
        $services = $configurator->services();

        // Override
        $services->set(MethodOverrideMiddleware::class)
            ->autowire()
            ->autoconfigure()
            ->public();

        // 加载中间件配置（供 CORS / 限流 / CSRF / Referer 等使用）
        $middlewareConfig = require BASE_PATH . '/config/middleware.php';

        // Cors：来源白名单与凭证开关由 config/middleware.php（env 驱动）控制
        $corsConfig = $middlewareConfig['cors'] ?? [];
        $services->set(CorsMiddleware::class)
            ->args([
                $corsConfig['allowed_origins'] ?? [],
                $corsConfig['allow_credentials'] ?? true,
            ])
            ->autoconfigure()->public();

		// ContextInitMiddleware
        $services->set(ContextInitMiddleware::class)
            ->autowire()
            ->autoconfigure()->public();	
			
		// CSRF
        $services->set(CsrfTokenGenerateMiddleware::class)
            ->autowire()
			->autoconfigure()
            ->autoconfigure()->public();
			

        // Cookie提示
        $services->set(CookieConsentMiddleware::class)
            ->autowire()
            ->autoconfigure()->public();

        // 熔断器
        $services->set(CircuitBreakerMiddleware::class)
            // ->args(['%kernel.project_dir%/storage/cache'])
            ->args([service('redis'), 5, 10, 'default'])
            ->autoconfigure()
            ->public();

        // IP Block
        $services->set(IpBlockMiddleware::class)
            ->args(['%kernel.project_dir%/config/iplist.php'])
            ->public();

        // XSS过滤（富文本白名单来自 config/middleware.php 的 xss 节；
        // 传入白名单后启用 HTMLPurifier，为空则降级全量 strip_tags）
        $services->set(XssFilterMiddleware::class)
            ->args([
                '$enabled'      => (bool) ($middlewareConfig['xss']['enabled'] ?? true),
                '$allowedHtml'  => $middlewareConfig['xss']['allowed_html'] ?? [],
                '$allowedCss'   => $middlewareConfig['xss']['allowed_css'] ?? [],
            ])
            ->autowire()
            ->public();

        // 动态注册：Rate_Limit 中间件（$middlewareConfig 已在上方加载）
        if ($middlewareConfig['rate_limit']['enabled']) {
            // 限流器
            $services->set(RateLimitMiddleware::class)
                ->args([
                    $middlewareConfig['rate_limit'],
                    service('redis'),
                    // '%kernel.project_dir%/storage/cache/',
                ])
                ->autoconfigure()
                ->public();
        }

        // 动态注册：CSRF 保护中间件 use Framework\Security\CsrfTokenManager;
        // Session 必须已注册（确保你的框架已启动 session）
        // non-shared：持有按请求解析的 'session' 引用（Workerman 常驻进程下
        // shared 会导致首个请求的 Session 实例与令牌状态被永久持有）
        $services->set(CsrfTokenManager::class)
            ->args([
                new Reference('session'),
                'csrf_token',
            ])
            ->share(false)
            ->public();

        if ($middlewareConfig['csrf_protection']['enabled']) {
            $services->set(CsrfProtectionMiddleware::class)
                ->args([
                    new Reference(CsrfTokenManager::class),
                    $middlewareConfig['csrf_protection']['token_name'],
                    $middlewareConfig['csrf_protection']['except'],
                    $middlewareConfig['csrf_protection']['error_message'],
                    $middlewareConfig['csrf_protection']['remove_after_validation'],
                ])
                ->public(); // 如果要在 Kernel 中使用，需 public
        }

        // 动态注册：Referer 检查中间件
        if ($middlewareConfig['referer_check']['enabled']) {
            $services->set(RefererCheckMiddleware::class)
                ->args([
                    $middlewareConfig['referer_check']['allowed_hosts'],
                    $middlewareConfig['referer_check']['allowed_schemes'],
                    $middlewareConfig['referer_check']['except'],
                    $middlewareConfig['referer_check']['strict'],
                    $middlewareConfig['referer_check']['error_message'],
                ])
                ->public();
        }

        // 注册debug中间件 默认不启动
        $services->set(DebugMiddleware::class)
            ->args([$middlewareConfig['debug']['enabled']])
            ->autowire()
            ->public();

        // 安全响应头中间件
        $services->set(SecurityHeadersMiddleware::class)
            ->args([$middlewareConfig['security_headers'] ?? []])
            ->public();

        // 敏感认证接口限流中间件（始终注册，启用与否由配置内 enabled 决定，
        // 避免它在全局中间件链中被容器解析时缺失）
        $services->set(LoginRateLimitMiddleware::class)
            ->args([
                service('redis'),
                $middlewareConfig['login_rate_limit'] ?? [],
            ])
            ->public();
    }

    public function boot(ContainerInterface $container): void {}
}
