<?php

declare(strict_types=1);

/**
 * This file is part of FssPHP Framework.
 *
 * @link     https://github.com/xuey490/project
 * @license  https://github.com/xuey490/project/blob/main/LICENSE
 *
 * @Filename: Framework.php
 * @Date: 2025-11-24
 * @Developer: xuey863toy
 * @Email: xuey863toy@gmail.com
 */

namespace Framework\Core;

use Framework\Basic\BaseJsonResponse;
use Framework\Container\Container;
use Framework\Middleware\MiddlewareDispatcher;
use Framework\Plugin\PluginManager;
use Framework\Plugin\PluginCacheManager;
use Psr\Log\LoggerInterface;
use Psr\SimpleCache\CacheInterface;
use RuntimeException;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Framework\Utils\ReflectionTypes;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\Routing\RouteCollection;
use Throwable;

/**
 * Class Framework.
 *
 * 框架主入口（单例）
 */
final class Framework
{
    // 核心路径常量（可通过配置覆盖）
    private const MAIN_CONTROLLER_DIR = BASE_PATH . '/app/Controllers';

    private const MAIN_CONTROLLER_NAMESPACE = 'App\Controllers';

    private const ROUTE_CACHE_FILE = BASE_PATH . '/storage/cache/routes.php';

    private const PLUGIN_CONFIG_FILE = BASE_PATH . '/config/plugin/plugins.php';

    private const DIR_PERMISSION = 0755; // 目录默认权限

    private static ?Framework $instance = null;

    private ?Request $request = null;

    private ContainerInterface $container;

    private Router $router;

    private MiddlewareDispatcher $middlewareDispatcher;

    private Kernel $kernel;

    private ?LoggerInterface $logger = null;

    private ?PluginManager $pluginManager = null;

    /**
     * 单例模式：禁止外部实例化.
     */
    private function __construct()
    {
        $this->initializeBasePath();
        $this->createRequiredDirs();
        // 动态注册 app 命名空间到 Composer 自动加载器
        // 新增应用只需在 config/apps.php 中配置，无需修改 composer.json 和 dump-autoload
        $this->registerAppAutoloadNamespaces();
        $this->initializeConfigAndContainer();
        $this->initializeDependencies();
    }

    /**
     * 防止克隆单例实例.
     */
    private function __clone(): void
    {
    }

    /**
     * 防止反序列化单例实例（修正为 public 可见性）.
     *
     * @throws RuntimeException
     */
    public function __wakeup(): void
    {
        // 反序列化时抛出异常，彻底禁止重建实例
        throw new RuntimeException('Cannot unserialize singleton');
    }

    /**
     * 单例模式：获取实例.
     */
    public static function getInstance(): Framework
    {
        if (self::$instance === null) {
            self::$instance = new self();
        }

        return self::$instance;
    }

    /**
     * 初始化 BASE_PATH.
     */
    private function initializeBasePath(): void
    {
        if (! defined('BASE_PATH')) {
            // 简化路径计算：基于当前文件位置定位项目根目录
            $base = realpath(dirname(__DIR__, 3));
            define('BASE_PATH', $base === false ? getcwd() : $base);
        }
    }

    /**
     * 创建必需目录（支持权限配置）.
     */
    private function createRequiredDirs(): void
    {
        $dirs = [
            BASE_PATH . '/storage/cache',
            BASE_PATH . '/storage/logs',
            BASE_PATH . '/storage/view',
        ];

        // 从配置获取目录权限（默认 0777）
        $permission = null;

        // config() 工具函数如果可用则使用，否则使用常量
        if (function_exists('config')) {
            /** @noinspection PhpUndefinedFunctionInspection */
            $permission = config('app.dir_permission', self::DIR_PERMISSION);
        }

        $permission = $permission ?? self::DIR_PERMISSION;

        foreach ($dirs as $dir) {
            if (! is_dir($dir) && ! mkdir($dir, (int) $permission, true) && ! is_dir($dir)) {
                throw new RuntimeException(sprintf('无法创建目录: %s', $dir));
            }
        }
    }

    /**
     * 动态注册应用命名空间到 Composer PSR-4 自动加载器.
     *
     * 从 config/apps.php 读取所有应用配置，自动注册 namespace → dir 映射。
     * 新增应用只需在 apps.php 中配置即可，无需修改 composer.json 和 dump-autoload。
     *
     * 注意：如果找不到 Composer ClassLoader（极端情况），会通过 error_log 记录警告，
     * 此时需要回退到手动修改 composer.json + dump-autoload。
     */
    private function registerAppAutoloadNamespaces(): void
    {
        // 查找 Composer 的 ClassLoader 实例
        $composerLoader = null;
        foreach (spl_autoload_functions() as $func) {
            if (is_array($func) && $func[0] instanceof \Composer\Autoload\ClassLoader) {
                $composerLoader = $func[0];
                break;
            }
        }
        if ($composerLoader === null) {
            error_log('[Framework] 找不到 Composer ClassLoader，动态注册 PSR-4 命名空间失败。'
                . '请确保 vendor/autoload.php 已加载。'
                . '如问题持续，请在 composer.json 中手动添加命名空间映射并执行 composer dump-autoload。');
            return;
        }

        $apps = $this->getAppsConfig();
        $registered = [];
        foreach ($apps as $key => $app) {
            if ($key === 'default') {
                continue;
            }
            $namespace = rtrim($app['namespace'] ?? '', '\\');
            $dir       = $app['dir'] ?? '';

            if ($namespace === '' || $dir === '') {
                continue;
            }

            // 推导基础命名空间和基础目录（去掉 \Controllers 后缀）
            // 例如 App\Admin\Controllers → App\Admin,  app/admin/Controllers → app/admin
            // 这样注册后，App\Admin\Models\、App\Admin\Providers\ 等均自动加载
            $baseNamespace = preg_replace('/\\\\Controllers$/', '', $namespace);
            $baseDir       = preg_replace('/\/Controllers$/D', '', $dir);

            if ($baseNamespace !== $namespace && $baseDir !== $dir && $baseDir !== '' && is_dir($baseDir)) {
                // 注册宽泛映射: App\Admin\ → app/admin/
                $prefix = $baseNamespace . '\\';
                $path   = $baseDir . '/';
                $composerLoader->addPsr4($prefix, $path);
                $registered[] = "$prefix => $path";
            } elseif (is_dir($dir)) {
                // fallback: 仅注册控制器命名空间（原行为）
                $prefix = $namespace . '\\';
                $composerLoader->addPsr4($prefix, $dir);
                $registered[] = "$prefix => $dir";
            }
        }
        if (!empty($registered)) {
            $this->logger?->info('[Framework] 动态注册 PSR-4 命名空间: ' . implode('; ', $registered));
        }
    }

    /**
     * 初始化配置和容器（核心流程）.
     */
    private function initializeConfigAndContainer(): void
    {
        // 1. 初始化容器
        Container::init();
        $this->container = Container::getInstance();

        // 2. 启动内核
        $this->kernel = new Kernel($this->container);
        $this->kernel->boot();

        // 3. 从容器获取日志服务
        try {
            $this->logger = $this->container->get('log');
        } catch (Throwable $e) {
            // 回退到 null，并在必要时使用 logError
            $this->logger = null;
            // 仅在调试时可能需要知道为什么日志初始化失败
            $this->logError('Logger initialization warning: ' . $e->getMessage());
        }
    }

    /**
     * 初始化路由和中间件.
     */
    private function initializeDependencies(): void
    {
        // 1. 初始化插件管理器
        $this->initializePluginManager();

        // 2. 加载路由（主应用 + 插件，支持缓存）
        $allRoutes = $this->loadAllRoutes();

        // 3. 初始化中间件调度器
        // 优先尝试容器获取，否则新建
        try {
            if ($this->container->has(MiddlewareDispatcher::class)) {
                $this->middlewareDispatcher = $this->container->get(MiddlewareDispatcher::class);
            } else {
                $this->middlewareDispatcher = new MiddlewareDispatcher($this->container);
            }
        } catch (Throwable $e) {
            // 回退
            $this->middlewareDispatcher = new MiddlewareDispatcher($this->container);
            $this->logError('Failed to initialize MiddlewareDispatcher: ' . $e->getMessage());
        }

        // 4. 初始化路由
        $this->router = new Router(
            $allRoutes,
            self::MAIN_CONTROLLER_NAMESPACE
        );
		// 5. 从容器获取缓存实例
		$cacheService = app('cache');

		// 6. 注入到 Router
		// 必须做类型检查，因为 Router 强类型要求 Psr\SimpleCache\CacheInterface
		if ($cacheService instanceof CacheInterface) {
			$this->router->setCache($cacheService);
		} else {
			// 假如你的 cache 是 PSR-6 (Symfony CacheItemPool)，可以用适配器转一下
			// $psr16Cache = new \Symfony\Component\Cache\Psr16Cache($cacheService);
			// $router->setCache($psr16Cache);
			
			// 或者记录个日志警告
			error_log("Warning: app('cache') does not implement PSR-16 SimpleCache.");
		}
		
		// 7. 配置安全策略 (可选，但推荐)
		$this->router->setSecurityPolicy(
			requireExplicitAction: false, // 默认关闭，建议开启，强制要求 #[Action]
			blacklist: []
		);

        // 8. 注入插件自动路由映射（/blog/post/list 风格）
        if ($this->pluginManager !== null) {
            $pluginAutoNamespaces = [];
            foreach ($this->pluginManager->getLoaded() as $pluginName => $manifest) {
                if (!is_string($pluginName) || $pluginName === '') {
                    continue;
                }
                $pluginAutoNamespaces[strtolower($pluginName)] = rtrim($manifest->namespace, '\\') . '\\Controllers';
            }
            $this->router->setPluginAutoRouteNamespaces($pluginAutoNamespaces);
        }

        // 9. 注入应用自动路由映射（/admin/xxx, /api/xxx 风格）
        $appNamespaces = $this->getAppAutoRouteNamespaces();
        if (!empty($appNamespaces)) {
            $this->router->setAppAutoRouteNamespaces($appNamespaces);
        }
		
    }

    /**
     * 初始化插件管理器
     */
    private function initializePluginManager(): void
    {
        // 检查插件配置文件是否存在
        if (!file_exists(self::PLUGIN_CONFIG_FILE)) {
            $this->pluginManager = null;
            return;
        }

        try {
            $pluginConfig = require self::PLUGIN_CONFIG_FILE;
            $this->pluginManager = new PluginManager($pluginConfig);
            $this->pluginManager->discover();
            $this->pluginManager->loadEnabled();

            $loadedPlugins = array_keys($this->pluginManager->getLoaded());
            if (!empty($loadedPlugins)) {
                $this->logger?->info('[Plugins] Loaded: ' . implode(', ', $loadedPlugins));
            }
        } catch (Throwable $e) {
            $this->logError('Failed to initialize PluginManager: ' . $e->getMessage());
            $this->pluginManager = null;
        }
    }

    /**
     * FPM入口：完整调度流程.
     */
    public function run(): void
    {
        $request  = Request::createFromGlobals();
        $response = $this->dispatch($request);
        $response->send();
    }

    /*
     * 由workerman调度
     * 传入的是symfony 的request
     */
    public function handleRequest(Request $request): Response
    {
        return $this->dispatch($request);
    }

    /**
     * 获取容器（对外提供接口）.
     */
    public function getContainer(): ContainerInterface
    {
        return $this->container;
    }

    /**
     * 核心统一调度入口（FPM/Workerman/Swoole 都走这里）.
     */
    private function dispatch(Request $request): Response
    {
        $start         = microtime(true);
        $this->request = $request;

        // 域名绑定解析：匹配 config/apps.php 中的 domain 字段
        // 命中后自动激活对应应用，URL 无需 prefix 前缀
        $this->resolveDomainApp($request);

        $response = new Response('', Response::HTTP_INTERNAL_SERVER_ERROR);

        try {
            $route = $this->router->match($this->request);
			
			
            if ($route === null) {
                $response = $this->handleNotFound();
                $this->logRequestAndResponse($this->request, $response, $start);
                return $response;
            }

            if ($this->isEasterEggRoute($route)) {
                $response = $this->handleEasterEgg($route);
                $this->logRequestAndResponse($this->request, $response, $start);
                return $response;
            }
			
            $this->request->attributes->set('_route', $route);

            $response = $this->middlewareDispatcher->dispatch(
                $this->request,
                fn (Request $req): Response => $this->callController($route)
            );

            $this->logRequestAndResponse($this->request, $response, $start);
            return $response;
        } catch (Throwable $e) {
            return $this->handleException($e);
        } finally {
            // Workerman 下必须释放
            $this->request = null;
        }
    }

    /**
     * 记录简单错误到 storage/logs/error.log（用于在容器日志不可用时回退）.
     */
    private function logError(string $message): void
    {
        $logDir = BASE_PATH . '/storage/logs';

        if (! is_dir($logDir)) {
            // 使用常量权限
            if (! mkdir($logDir, self::DIR_PERMISSION, true) && ! is_dir($logDir)) {
                return; // 无法创建日志目录，放弃记录
            }
        }

        $file = $logDir . '/error.log';
        $time = date('Y-m-d H:i:s');

        file_put_contents($file, "[{$time}] {$message}\n", FILE_APPEND);
    }


    /**
     * 加载所有路由（手动+注解，支持环境区分的缓存）.
     */
    private function loadAllRoutes(): RouteCollection
    {
        $isProduction = false;
        if (function_exists('config')) {
            /** @noinspection PhpUndefinedFunctionInspection */
            $isProduction = (string) config('app.env') === 'prod';
        }

        // 生产环境且缓存存在时，直接加载缓存
        // 统一走 PluginCacheManager 的 HMAC 签名通道：原实现直接 unserialize
        // 无完整性校验，storage 目录被污染即构成 POP 链 RCE；
        // 且与 PluginCacheManager 双写同一缓存文件，格式必须一致
        if ($isProduction && file_exists(self::ROUTE_CACHE_FILE)) {
            $cacheManager = new PluginCacheManager();
            $routes = $cacheManager->getCachedRoutes();
            if ($routes instanceof RouteCollection) {
                $this->logger?->info('Loaded routes from cache');
                return $routes;
            }

            $this->logger?->warning('Route cache is invalid, regenerating');
            unlink(self::ROUTE_CACHE_FILE);
        }

        // 1. 加载手动路由
        $manualRoutes = null;
        $manualCount  = 0;
        $allRoutes    = new RouteCollection();

        $routesFile = BASE_PATH . '/config/routes.php';
        if (file_exists($routesFile)) {
            $manualRoutes = require $routesFile;
            if ($manualRoutes instanceof RouteCollection) {
                $allRoutes->addCollection($manualRoutes);
                $manualCount = $manualRoutes->count();
            }
        }

        // 2. 加载 Attribute 注解路由（多应用 + 主应用）
        $appConfigs = $this->getAppsConfig();
        $annotatedCount = 0;

        // 构建多应用控制器目录映射 [namespace => dir]
        $appControllerDirs = [];
        foreach ($appConfigs as $appKey => $app) {
            $dir = $app['dir'] ?? '';
            $ns  = $app['namespace'] ?? '';
            if ($dir && $ns && is_dir($dir)) {
                $nsKey = rtrim($ns, '\\');
                if (!isset($appControllerDirs[$nsKey])) {
                    $appControllerDirs[$nsKey] = $dir;
                }
            }
        }

        // 始终包含默认应用目录（兜底）
        if (!isset($appControllerDirs[self::MAIN_CONTROLLER_NAMESPACE])) {
            $appControllerDirs[self::MAIN_CONTROLLER_NAMESPACE] = self::MAIN_CONTROLLER_DIR;
        }

        $attrLoader = new AttributeRouteLoader(
            self::MAIN_CONTROLLER_DIR,
            self::MAIN_CONTROLLER_NAMESPACE
        );

        $annotatedRoutes = match (true) {
            count($appControllerDirs) === 1 => $attrLoader->loadRoutes(),
            default => $attrLoader->loadRoutesFromMultipleDirs($appControllerDirs),
        };

        $allRoutes->addCollection($annotatedRoutes);
        $annotatedCount = $annotatedRoutes->count();

        // 3. 加载插件路由
        $pluginCount = 0;
        if ($this->pluginManager !== null) {
            $pluginControllerDirs = $this->pluginManager->getControllerDirs();
            if (!empty($pluginControllerDirs)) {
                $pluginRoutes = $attrLoader->loadRoutesFromMultipleDirs($pluginControllerDirs);
                $allRoutes->addCollection($pluginRoutes);
                $pluginCount = $pluginRoutes->count();
            }
        }

        // 生产环境缓存路由
        if ($isProduction) {
            $this->cacheRoutes($allRoutes);
        }

        $this->logger?->info(sprintf(
            '[Route Loaded] Loaded %d routes (manual: %d, annotated: %d, plugins: %d)',
            $allRoutes->count(),
            $manualCount,
            $annotatedCount,
            $pluginCount
        ));

        return $allRoutes;
    }

    /**
     * 获取插件管理器
     *
     * @return PluginManager|null
     */
    public function getPluginManager(): ?PluginManager
    {
        return $this->pluginManager;
    }

    /**
     * 获取多应用配置
     *
     * @return array<string, array{dir: string, namespace: string, prefix: string}>
     */
    private function getAppsConfig(): array
    {
        static $apps = null;
        if ($apps !== null) {
            return $apps;
        }

        $configFile = BASE_PATH . '/config/apps.php';
        if (file_exists($configFile)) {
            $apps = require $configFile;
        }

        if (!is_array($apps)) {
            $apps = [];
        }

        // 始终保证 default 应用存在（向后兼容）
        if (!isset($apps['default'])) {
            $apps = array_merge([
                'default' => [
                    'dir'       => self::MAIN_CONTROLLER_DIR,
                    'namespace' => self::MAIN_CONTROLLER_NAMESPACE,
                    'prefix'    => '',
                ],
            ], $apps);
        }

        return $apps;
    }

    /**
     * 获取应用自动路由命名空间映射
     *
     * 格式: [ 'admin' => 'App\Admin\Controllers', 'api' => 'App\Api\Controllers' ]
     * 用于 Router 自动路由解析 /admin/xxx → App\Admin\Controllers\XxxController
     *
     * @return array<string, string>
     */
    private function getAppAutoRouteNamespaces(): array
    {
        $apps = $this->getAppsConfig();
        $map  = [];

        foreach ($apps as $key => $app) {
            // default 应用无前缀，不加入自动路由映射（作为最终兜底）
            if ($key === 'default') {
                continue;
            }
            $prefix = $app['prefix'] ?? $key;
            if ($prefix === '') {
                $prefix = $key;
            }
            $ns     = $app['namespace'] ?? '';
            if (is_string($prefix) && $prefix !== '' && $ns !== '') {
                $map[strtolower(trim($prefix))] = rtrim($ns, '\\');
            }
        }

        return $map;
    }

    /**
     * 解析域名绑定：根据请求 Host 匹配 config/apps.php 中的 domain 配置.
     *
     * 匹配成功后，将 app key 写入请求属性 _domain_app，
     * Router 据此可在无 URL prefix 的情况下直接路由到对应应用。
     */
    private function resolveDomainApp(Request $request): void
    {
        $host = $request->getHost();
        if ($host === '') {
            return;
        }

        $apps = $this->getAppsConfig();
        foreach ($apps as $key => $app) {
            if ($key === 'default') {
                continue;
            }
            $domain = $app['domain'] ?? '';
        }
    }

    /**
     * 缓存路由集合（统一走 PluginCacheManager：HMAC 签名防篡改 + 原子性由调用方保证）.
     */
    private function cacheRoutes(RouteCollection $routes): void
    {
        $cacheManager = new PluginCacheManager();
        if ($cacheManager->cacheRoutes($routes)) {
            chmod(self::ROUTE_CACHE_FILE, 0644); // 缓存文件权限只读
        }
    }

    /**
     * 调用控制器方法（优化参数解析和返回值处理）.
     *
     * @param array<string,mixed> $route
     */
    private function callController(array $route): Response
    {
        $controllerClass = $route['controller'] ?? '';
        $method          = $route['method']     ?? '';
        $routeParams     = $route['params']     ?? [];

        if ($controllerClass === '' || $method === '') {
            return $this->handleNotFound();
        }

        // 运行时兜底：插件未安装/已卸载(或未启用)时，禁止继续访问插件控制器
        if (! $this->isPluginControllerAvailable($controllerClass)) {
            return BaseJsonResponse::error('插件未安装或已卸载', Response::HTTP_NOT_FOUND);
        }

        // 从容器获取控制器实例（支持依赖注入）
        //$controller = $this->container->get($controllerClass);
        // 它会尝试从容器获取，如果获取不到，会自动 new 并执行我们注入逻辑#
        $controller = \Framework\Core\App::make($controllerClass);

        // 处理路径参数和查询参数的类型转换
        $this->processRequestParameters($controllerClass, $method, $routeParams);

        // 解析控制器方法参数（Symfony ArgumentResolver）
        $argumentResolver = new ArgumentResolver();
        $arguments        = $argumentResolver->getArguments($this->request, [$controller, $method]);

        // 调用控制器方法
        $response = $controller->{$method}(...$arguments);

        // 统一处理返回值
        return $this->normalizeResponse($response);
    }

    /**
     * 判断插件控制器当前是否可访问（已安装且启用）
     */
    private function isPluginControllerAvailable(string $controllerClass): bool
    {
        if (!str_starts_with($controllerClass, 'Plugins\\')) {
            return true;
        }

        $segments = explode('\\', $controllerClass);
        $pluginNamespaceName = $segments[1] ?? '';
        if ($pluginNamespaceName === '') {
            return false;
        }

        if (!file_exists(self::PLUGIN_CONFIG_FILE)) {
            return false;
        }

        $config = require self::PLUGIN_CONFIG_FILE;
        $installed = is_array($config['installed'] ?? null) ? $config['installed'] : [];
        if (empty($installed)) {
            return false;
        }

        $pluginKey = null;
        if (array_key_exists($pluginNamespaceName, $installed)) {
            $pluginKey = $pluginNamespaceName;
        } else {
            $needle = strtolower($pluginNamespaceName);
            foreach (array_keys($installed) as $name) {
                if (strtolower((string) $name) === $needle) {
                    $pluginKey = (string) $name;
                    break;
                }
            }
        }

        if ($pluginKey === null) {
            return false;
        }

        $pluginInfo = is_array($installed[$pluginKey] ?? null) ? $installed[$pluginKey] : [];
        return ($pluginInfo['enabled'] ?? false) === true;
    }

    /**
     * 处理请求参数类型转换.
     *
     * @param class-string        $controllerClass
     * @param array<string,mixed> $routeParams
     */
    private function processRequestParameters(string $controllerClass, string $method, array $routeParams): void
    {
        try {
            $reflection = new \ReflectionMethod($controllerClass, $method);
        } catch (Throwable $e) {
            // 如果反射失败则跳过类型转换
            $this->logger?->warning('ReflectionMethod failed', ['exception' => $e]);
            return;
        }

        foreach ($reflection->getParameters() as $param) {
            $paramName = $param->getName();
            $type      = $param->getType();

            // 优先获取路径参数，其次查询参数
            if (array_key_exists($paramName, $routeParams)) {
                $value = $routeParams[$paramName];
            } elseif ($this->request->query->has($paramName)) {
                $value = $this->request->query->get($paramName);
            } else {
                // 无参数值，跳过
                continue;
            }

            // 内置类型转换
            $namedType = ReflectionTypes::asNamed($type);
            if ($value !== null && $namedType !== null && $namedType->isBuiltin()) {
                $typedName = $namedType->getName();
                $value     = $this->castValueToType($value, $typedName);
                $this->request->attributes->set($paramName, $value);
            }
        }
    }

    /**
     * 类型转换工具方法.
     */
    private function castValueToType(mixed $value, string $type): mixed
    {
        return match ($type) {
            'int'    => (int) $value,
            'float'  => (float) $value,
            'bool'   => (bool) filter_var((string) $value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?: false,
            'string' => (string) $value,
            'array'  => is_array($value) ? $value : explode(',', (string) $value),
            default  => $value,
        };
    }

    /**
     * 标准化响应格式.
     */
    private function normalizeResponse(mixed $response): Response
    {
        if ($response instanceof Response) {
            return $response;
        }

        if ($response === null) {
            return new Response('', Response::HTTP_NO_CONTENT);
        }

        if (is_array($response) || is_object($response)) {
            $payload = json_encode($response, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $payload = $payload === false ? '' : $payload;

            return new Response(
                $payload,
                Response::HTTP_OK,
                ['Content-Type' => 'application/json']
            );
        }

        return new Response((string) $response, Response::HTTP_OK);
    }

    /**
     * 处理 404 错误.
     */
    private function handleNotFound(): Response
    {
        $content = '404 Not Found';
        try {
            $content = view('errors/404.html.twig', [
                'status_code' => 404,
                'path'        => $this->request->getPathInfo(),
            ]);
        } catch (Throwable) {
            // ignore
        }
        return new Response($content, Response::HTTP_NOT_FOUND);
    }


    /**
     * 处理异常.
     */
    private function handleException(Throwable $e): Response
    {
        // 异常可观测性：进入渲染前先上报日志（原实现零日志，生产异常无痕迹）
        try {
            if ($this->container->has('log')) {
                /** @var \Psr\Log\LoggerInterface $logger */
                $logger = $this->container->get('log');
                $logger->error('[Framework] Uncaught exception rendered', [
                    'class'   => get_class($e),
                    'message' => $e->getMessage(),
                    'file'    => $e->getFile() . ':' . $e->getLine(),
                    'uri'     => $this->request?->getRequestUri(),
                ]);
            } else {
                $this->logError(sprintf(
                    '[Framework] Uncaught exception: %s: %s in %s:%d',
                    get_class($e),
                    $e->getMessage(),
                    $e->getFile(),
                    $e->getLine()
                ));
            }
        } catch (Throwable $logFail) {
            // 日志通道故障不影响异常响应
        }

        $statusCode = Response::HTTP_INTERNAL_SERVER_ERROR;

        if ($e instanceof HttpExceptionInterface) {
            $statusCode = (int) $e->getStatusCode();
        } else {
            $code = (int) $e->getCode();
            if ($code >= 400 && $code <= 599) {
                $statusCode = $code;
            }
        }

        // 准备模板所需的所有变量（直接传递具体值，不依赖模板函数）
        $templateVars = [
            // 异常信息
            'exception_class'   => get_class($e),
            'exception_code'    => $statusCode,
            'exception_message' => $e->getMessage(),
            'exception_file'    => $e->getFile(),
            'exception_line'    => $e->getLine(),
            'trace'             => $e->getTraceAsString(),
            'stack_frames'      => count($e->getTrace()), // 堆栈帧数

            // 请求信息（从当前 request 对象获取）
            'request_method' => $this->request->getMethod(),
            'request_uri'    => $this->request->getUri(),
            'client_ip'      => $this->request->getClientIp() ?: 'unknown',
            'request_time'   => date('Y-m-d H:i:s'),
            'user_agent'     => $this->request->headers->get('User-Agent') ?: 'unknown',

            // 环境信息（从容器或配置获取）
            'php_version' => PHP_VERSION,
            'app_env'     => function_exists('config') ? config('app.env') : 'prod',
            'app_debug'   => function_exists('config') ? config('app.debug') : false,
        ];

        // 开发环境渲染调试模板
        $content = '';
        try {
            if (function_exists('config') && config('app.debug')) {
                $content = view('errors/debug.html.twig', $templateVars);
            } else {
                $content = view('errors/500.html.twig', [
                    'status_code' => $statusCode,
                    'status_text' => Response::$statusTexts[$statusCode] ?? 'Server Error',
                    'message'     => 'An unexpected error occurred. Please try again later. 程序发生错误，请稍后再试！',
                ]);
				//$content = view('errors/debug.html.twig', $templateVars);
            }
        } catch (Throwable $e2) {
            // 记录渲染模板失败的错误日志
            $this->logError('Failed to render exception view: ' . $e2->getMessage());
            // 兜底返回简单的错误文本，避免二次报错
            $content = 'Server Error~';
        }

        return new Response($content, $statusCode);
    }

    /**
     * 彩蛋路由判断.
     *
     * @param array<string,mixed> $route
     */
    private function isEasterEggRoute(array $route): bool
    {
        if (!isset($route['controller'], $route['method'])) {
            return false;
        }

        return
            ($route['controller'] === '__FrameworkVersionController__' && $route['method'] === '__showVersion__')
            || ($route['controller'] === '__FrameworkTeamController__' && $route['method'] === '__showTeam__');
    }

    /**
     * 处理彩蛋响应.
     *
     * @param array<string,mixed> $route
     */
    private function handleEasterEgg(array $route): Response
    {
        if (isset($route['controller']) && $route['controller'] === '__FrameworkVersionController__') {
            return EasterEgg::getResponse();
        }

        return EasterEgg::getTeamResponse();
    }

    /**
     * 记录请求和响应日志.
     */
    private function logRequestAndResponse(Request $request, Response $response, float $startTime): void
    {
        $duration = microtime(true) - $startTime;

        try {
            $this->logger?->info('[Request processed]', [
                'method'   => $request->getMethod(),
                'path'     => $request->getPathInfo(),
                'status'   => $response->getStatusCode(),
                'duration' => round($duration * 1000, 2) . 'ms', // 转换为毫秒
                'ip'       => $request->getClientIp(),
            ]);
        } catch (Throwable $e) {
            // 回退到文件日志
            $this->logError('Failed to write structured request log: ' . $e->getMessage());
        }
    }
}
