<?php

declare(strict_types=1);

/**
 * This file is part of Fssphp Framework.
 *
 * @link     https://github.com/xuey490/project
 * @license  https://github.com/xuey490/project/blob/main/LICENSE
 *
 * @Filename: PluginCacheManager.php
 * @Date: 2025-03-31
 * @Developer: Fssphp Team
 * @Email: xuey863toy@gmail.com
 */

namespace Framework\Plugin;

use Psr\SimpleCache\CacheInterface;
use Symfony\Component\Routing\RouteCollection;
use RuntimeException;

/**
 * 插件缓存管理器
 *
 * 管理插件相关的缓存：
 * - 路由缓存
 * - 插件清单缓存
 * - 插件配置缓存
 *
 * @package Framework\Plugin
 */
class PluginCacheManager
{
    /**
     * 缓存键前缀
     */
    private const CACHE_PREFIX = 'plugin_';

    /**
     * 路由缓存文件
     */
    private const ROUTE_CACHE_FILE = BASE_PATH . '/storage/cache/routes.php';

    /**
     * 插件缓存目录
     */
    private const PLUGIN_CACHE_DIR = BASE_PATH . '/storage/cache/plugins';

    /**
     * PSR-16 缓存实例
     *
     * @var CacheInterface|null
     */
    private ?CacheInterface $cache = null;

    /**
     * 是否启用缓存
     *
     * @var bool
     */
    private bool $cacheEnabled = true;

    /**
     * 默认缓存有效期（秒）
     *
     * @var int
     */
    private int $defaultTtl = 3600;

    /**
     * 构造函数
     */
    public function __construct()
    {
        $this->ensureCacheDirectory();
    }

    /**
     * 设置缓存实例
     *
     * @param CacheInterface $cache
     * @return self
     */
    public function setCache(CacheInterface $cache): self
    {
        $this->cache = $cache;
        return $this;
    }

    /**
     * 设置是否启用缓存
     *
     * @param bool $enabled
     * @return self
     */
    public function setCacheEnabled(bool $enabled): self
    {
        $this->cacheEnabled = $enabled;
        return $this;
    }

    /**
     * 设置默认缓存有效期
     *
     * @param int $ttl
     * @return self
     */
    public function setDefaultTtl(int $ttl): self
    {
        $this->defaultTtl = $ttl;
        return $this;
    }

    /**
     * 清除所有插件相关缓存
     *
     * @return bool
     */
    public function clearAll(): bool
    {
        $success = true;

        // 清除路由缓存
        if (!$this->clearRouteCache()) {
            $success = false;
        }

        // 清除插件清单缓存
        if (!$this->clearManifestCache()) {
            $success = false;
        }

        // 清除插件配置缓存
        if (!$this->clearConfigCache()) {
            $success = false;
        }

        // 清除 PSR-16 缓存
        if ($this->cache !== null) {
            try {
                // 只清除插件相关的缓存
                $keys = ['manifests', 'controller_dirs'];
                foreach ($keys as $key) {
                    $this->cache->delete(self::CACHE_PREFIX . $key);
                }
            } catch (\Throwable $e) {
                $success = false;
            }
        }

        return $success;
    }

    /**
     * 清除路由缓存
     *
     * @return bool
     */
    public function clearRouteCache(): bool
    {
        if (file_exists(self::ROUTE_CACHE_FILE)) {
            return unlink(self::ROUTE_CACHE_FILE);
        }
        return true;
    }

    /**
     * 清除插件清单缓存
     *
     * @return bool
     */
    public function clearManifestCache(): bool
    {
        $success = true;
        foreach ([self::PLUGIN_CACHE_DIR . '/manifests.php', self::PLUGIN_CACHE_DIR . '/manifests.json'] as $manifestCacheFile) {
            if (file_exists($manifestCacheFile) && !unlink($manifestCacheFile)) {
                $success = false;
            }
        }

        // 也清除 PSR-16 缓存
        if ($this->cache !== null) {
            try {
                $this->cache->delete(self::CACHE_PREFIX . 'manifests');
            } catch (\Throwable $e) {
                return false;
            }
        }

        return true;
    }

    /**
     * 清除配置缓存
     *
     * @param string|null $pluginName 插件名称，null 清除全部
     * @return bool
     */
    public function clearConfigCache(?string $pluginName = null): bool
    {
        $configCacheDir = self::PLUGIN_CACHE_DIR . '/configs';

        if ($pluginName !== null) {
            // 清除指定插件的配置缓存（清理名称防目录穿越，兼容新旧缓存格式）
            $safeName = $this->sanitizePluginName($pluginName);
            foreach (["{$configCacheDir}/{$safeName}.php", "{$configCacheDir}/{$safeName}.json"] as $cacheFile) {
                if (file_exists($cacheFile)) {
                    return unlink($cacheFile);
                }
            }
        } else {
            // 清除所有配置缓存（兼容旧 .php 与新 .json 两种缓存文件）
            if (is_dir($configCacheDir)) {
                $files = array_merge(
                    glob($configCacheDir . '/*.php') ?: [],
                    glob($configCacheDir . '/*.json') ?: []
                );
                foreach ($files as $file) {
                    unlink($file);
                }
            }
        }

        return true;
    }

    /**
     * 路由缓存签名密钥
     *
     * 使用 JWT 密钥对序列化后的路由缓存进行 HMAC 完整性签名，
     * 防止缓存文件被篡改后经 unserialize 触发 PHP 对象注入。
     */
    private const ROUTE_CACHE_SIGN_KEY_FALLBACK = 'fssphp-route-cache';

    /**
     * 获取缓存的路由集合
     *
     * @return RouteCollection|null
     */
    public function getCachedRoutes(): ?RouteCollection
    {
        if (!file_exists(self::ROUTE_CACHE_FILE)) {
            return null;
        }

        try {
            $raw = file_get_contents(self::ROUTE_CACHE_FILE);
            if ($raw === false) {
                return null;
            }

            $serialized = $this->verifySignedPayload($raw);
            if ($serialized === null) {
                // 签名校验失败（文件被篡改或为旧格式），丢弃并重建缓存
                $this->clearRouteCache();
                return null;
            }

            $routes = unserialize($serialized, ['allowed_classes' => true]);
            return $routes instanceof RouteCollection ? $routes : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * 缓存路由集合
     *
     * @param RouteCollection $routes
     * @return bool
     */
    public function cacheRoutes(RouteCollection $routes): bool
    {
        $this->ensureCacheDirectory(dirname(self::ROUTE_CACHE_FILE));

        try {
            $serialized = serialize($routes);
            $signed = $this->signPayload($serialized);
            return file_put_contents(self::ROUTE_CACHE_FILE, $signed) !== false;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * 对序列化载荷生成 HMAC-SHA256 签名
     *
     * @param string $serialized 序列化后的载荷
     * @return string "签名:载荷" 格式的字符串
     */
    private function signPayload(string $serialized): string
    {
        return hash_hmac('sha256', $serialized, $this->getSignKey()) . ':' . $serialized;
    }

    /**
     * 校验并还原签名载荷
     *
     * @param string $raw 文件内容（"签名:载荷" 格式）
     * @return string|null 校验通过返回原序列化载荷，否则返回 null
     */
    private function verifySignedPayload(string $raw): ?string
    {
        $separatorPos = strpos($raw, ':');
        if ($separatorPos === false || $separatorPos !== 64) {
            return null; // SHA-256 十六进制签名固定 64 字符
        }

        $signature = substr($raw, 0, 64);
        $serialized = substr($raw, 65);
        if ($serialized === '') {
            return null;
        }

        $expected = hash_hmac('sha256', $serialized, $this->getSignKey());
        // 使用 hash_equals 防止时序攻击
        if (!hash_equals($expected, $signature)) {
            return null;
        }

        return $serialized;
    }

    /**
     * 获取缓存签名密钥
     *
     * @return string
     */
    private function getSignKey(): string
    {
        $secret = '';
        if (function_exists('config')) {
            $secret = (string) (config('jwt.secret') ?? '');
        }

        return $secret !== '' ? $secret : self::ROUTE_CACHE_SIGN_KEY_FALLBACK;
    }

    /**
     * 获取缓存的插件清单
     *
     * @return array<mixed>|null
     */
    public function getCachedManifests(): ?array
    {
        // 优先使用 PSR-16 缓存
        if ($this->cache !== null && $this->cacheEnabled) {
            try {
                $cached = $this->cache->get(self::CACHE_PREFIX . 'manifests');
                if (is_array($cached)) {
                    return $cached;
                }
            } catch (\Throwable $e) {
                // 回退到文件缓存
            }
        }

        // 文件缓存（JSON 格式，避免 unserialize 反序列化风险）
        $cacheFile = self::PLUGIN_CACHE_DIR . '/manifests.json';
        if (file_exists($cacheFile)) {
            try {
                $data = file_get_contents($cacheFile);
                if ($data === false || $data === '') {
                    return null;
                }
                $decoded = json_decode($data, true);
                return is_array($decoded) ? $decoded : null;
            } catch (\Throwable $e) {
                return null;
            }
        }

        return null;
    }

    /**
     * 缓存插件清单
     *
     * @param array<mixed> $manifests
     * @return bool
     */
    public function cacheManifests(array $manifests): bool
    {
        $encoded = json_encode($manifests, JSON_UNESCAPED_UNICODE);

        // PSR-16 缓存
        if ($this->cache !== null && $this->cacheEnabled) {
            try {
                $this->cache->set(self::CACHE_PREFIX . 'manifests', $manifests, $this->defaultTtl);
            } catch (\Throwable $e) {
                // 继续使用文件缓存
            }
        }

        // 文件缓存
        $cacheFile = self::PLUGIN_CACHE_DIR . '/manifests.json';
        $this->ensureCacheDirectory(dirname($cacheFile));

        return $encoded !== false && file_put_contents($cacheFile, $encoded) !== false;
    }

    /**
     * 获取缓存的控制器目录
     *
     * @return array<mixed>|null
     */
    public function getCachedControllerDirs(): ?array
    {
        if ($this->cache !== null && $this->cacheEnabled) {
            try {
                $cached = $this->cache->get(self::CACHE_PREFIX . 'controller_dirs');
                if (is_array($cached)) {
                    return $cached;
                }
            } catch (\Throwable $e) {
                return null;
            }
        }

        return null;
    }

    /**
     * 缓存控制器目录
     *
     * @param array<mixed> $dirs
     * @return bool
     */
    public function cacheControllerDirs(array $dirs): bool
    {
        if ($this->cache !== null && $this->cacheEnabled) {
            try {
                return $this->cache->set(self::CACHE_PREFIX . 'controller_dirs', $dirs, $this->defaultTtl);
            } catch (\Throwable $e) {
                return false;
            }
        }

        return true;
    }

    /**
     * 获取插件配置缓存
     *
     * @param string $pluginName
     * @return array<mixed>|null
     */
    public function getCachedPluginConfig(string $pluginName): ?array
    {
        if ($this->cache !== null && $this->cacheEnabled) {
            try {
                $cached = $this->cache->get(self::CACHE_PREFIX . "config_{$pluginName}");
                if (is_array($cached)) {
                    return $cached;
                }
            } catch (\Throwable $e) {
                // 回退到文件缓存
            }
        }

        // 文件缓存
        $cacheFile = self::PLUGIN_CACHE_DIR . '/configs/' . $this->sanitizePluginName($pluginName) . '.json';
        if (file_exists($cacheFile)) {
            try {
                $data = file_get_contents($cacheFile);
                if ($data === false || $data === '') {
                    return null;
                }
                $decoded = json_decode($data, true);
                return is_array($decoded) ? $decoded : null;
            } catch (\Throwable $e) {
                return null;
            }
        }

        return null;
    }

    /**
     * 缓存插件配置
     *
     * @param string $pluginName
     * @param array<mixed> $config
     * @return bool
     */
    public function cachePluginConfig(string $pluginName, array $config): bool
    {
        $encoded = json_encode($config, JSON_UNESCAPED_UNICODE);

        // PSR-16 缓存
        if ($this->cache !== null && $this->cacheEnabled) {
            try {
                $this->cache->set(self::CACHE_PREFIX . "config_{$pluginName}", $config, $this->defaultTtl);
            } catch (\Throwable $e) {
                // 继续使用文件缓存
            }
        }

        // 文件缓存
        $configCacheDir = self::PLUGIN_CACHE_DIR . '/configs';
        $this->ensureCacheDirectory($configCacheDir);

        $cacheFile = "{$configCacheDir}/" . $this->sanitizePluginName($pluginName) . '.json';
        return file_put_contents($cacheFile, $encoded) !== false;
    }

    /**
     * 清理插件名称，防止经缓存文件路径造成目录穿越
     *
     * @param string $pluginName 插件名称
     * @return string 仅包含字母、数字、下划线、连字符的名称
     */
    private function sanitizePluginName(string $pluginName): string
    {
        return preg_replace('/[^A-Za-z0-9_\-]/', '', $pluginName) ?: 'unknown';
    }

    /**
     * 确保缓存目录存在
     *
     * @param string|null $dir
     */
    private function ensureCacheDirectory(?string $dir = null): void
    {
        $dir = $dir ?? self::PLUGIN_CACHE_DIR;

        if (!is_dir($dir)) {
            if (!mkdir($dir, 0755, true) && !is_dir($dir)) {
                throw new RuntimeException("无法创建缓存目录: {$dir}");
            }
        }
    }

    /**
     * 获取缓存统计信息
     *
     * @return array<mixed> */
    public function getStats(): array
    {
        $stats = [
            'route_cache_exists' => file_exists(self::ROUTE_CACHE_FILE),
            'route_cache_size' => 0,
            'manifest_cache_exists' => file_exists(self::PLUGIN_CACHE_DIR . '/manifests.json'),
            'config_cache_count' => 0,
            'config_cache_size' => 0,
        ];

        if ($stats['route_cache_exists']) {
            $stats['route_cache_size'] = filesize(self::ROUTE_CACHE_FILE) ?: 0;
        }

        $configCacheDir = self::PLUGIN_CACHE_DIR . '/configs';
        if (is_dir($configCacheDir)) {
            $files = array_merge(
                glob($configCacheDir . '/*.php') ?: [],
                glob($configCacheDir . '/*.json') ?: []
            );
            $stats['config_cache_count'] = count($files);
            foreach ($files as $file) {
                $stats['config_cache_size'] += filesize($file) ?: 0;
            }
        }

        return $stats;
    }
}
