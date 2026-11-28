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
use Framework\Utils\LoggerCache;
use Framework\Log\LoggerService;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

final class LoggerServiceProvider implements ServiceProviderInterface
{
    // public function __invoke(ContainerConfigurator $configurator): void
    public function register(ContainerConfigurator $configurator): void
    {
        $services = $configurator->services();
        // 注册 log 服务
		
		$logConfig = require BASE_PATH . '/config/log.php';
		
        $services->set(LoggerService::class)
            ->args([$logConfig])
            ->public();

        $services->set('log', LoggerService::class)
            ->args([$logConfig])
            ->public();

        $services->set('log_cache', LoggerCache::class)
            // LoggerCache 构造签名为 (string $channel, string $logFile)，
            // 传整个配置数组会在解析时 TypeError——改为映射所需键
            ->args([
                $logConfig['channel'] ?? 'app',
                $logConfig['file'] ?? (BASE_PATH . '/storage/app.log'),
            ])
            ->public();
    }

    public function boot(ContainerInterface $container): void
    # public function boot(ContainerConfigurator $container): void
    {}
}
