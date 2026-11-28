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
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/*
* 注册全局的request 服务
*/
final class RequestProvider implements ServiceProviderInterface
{
    // public function __invoke(ContainerConfigurator $configurator): void
    public function register(ContainerConfigurator $configurator): void
    {
        $services = $configurator->services();

        // 注册 RequestStack（用于在工厂中获取当前请求）
        $services->set(RequestStack::class);


        // 1. 注册 Request 服务（Workerman 常驻进程必须 non-shared）
        // shared 单例会永久持有首个请求导致跨请求串扰。请求对象应优先经
        // ContextBag / RequestStack 获取（BaseController 已优先 ContextBag），
        // 容器兜底分支每次解析都需新建实例。
        $services->set(\Symfony\Component\HttpFoundation\Request::class)
            ->factory([\Symfony\Component\HttpFoundation\Request::class, 'createFromGlobals'])
            ->share(false)
            ->public();

        $services->set('request', Request::class)
            ->factory([Request::class, 'createFromGlobals'])
            ->share(false)
            ->public();
    }

    public function boot(ContainerInterface $container): void
    # public function boot(ContainerConfigurator $container): void
    {}
}
