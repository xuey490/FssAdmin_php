<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Services\ServerMonitorService;
use App\Services\RedisMonitorService;
use Framework\Basic\BaseController;
use Framework\Basic\BaseJsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Framework\Attributes\Route;
use Framework\Attributes\Auth;
use Framework\Attributes\Permission;

class ServerController extends BaseController
{
    /**
     * @return mixed
     */
    protected ServerMonitorService $serverMonitorService;
    /**
     * @return mixed
     */
    protected RedisMonitorService $redisMonitorService;

    protected function initialize(): void
    {
        $this->serverMonitorService = new ServerMonitorService();
        $this->redisMonitorService = new RedisMonitorService();
    }

    // ==================== 服务器监控 ====================

    #[Route(path: '/api/core/server/monitor', methods: ['GET'], name: 'server.monitor')]
    #[Auth(required: true)]
    #[Permission(['core:server:monitor'])]
    public function monitor(Request $request): BaseJsonResponse
    {
        $info = $this->serverMonitorService->getServerInfo();
        return $this->success($info);
    }

    // ==================== 缓存管理 ====================

    #[Route(path: '/api/core/server/cache', methods: ['GET'], name: 'server.cache.info')]
    #[Auth(required: true)]
    #[Permission(['core:server:cache'])]
    public function getCacheInfo(Request $request): BaseJsonResponse
    {
        $info = $this->serverMonitorService->getCacheInfo();
        return $this->success($info);
    }

    // ==================== Redis管理 ====================

    #[Route(path: '/api/core/server/redis', methods: ['GET'], name: 'server.redis.info')]
    #[Auth(required: true)]
    #[Permission('core:server:redis')]
    public function getRedisInfo(Request $request): BaseJsonResponse
    {
        if (!extension_loaded('redis') && !class_exists('\Predis\Client')) {
            return $this->fail('Redis扩展未安装');
        }

        $info = $this->redisMonitorService->getFullInfo();
        return $this->success($info);
    }

    #[Route(path: '/api/core/server/redis/browser/level1', methods: ['GET'], name: 'server.redis.browser.level1')]
    #[Auth(required: true)]
    // 注意：这组 browser 接口是「缓存管理」页（菜单 slug 为空）专用的数据源，
    // 不能套用 core:server:redis —— 那是「Redis监控」菜单的权限标识，
    // 只授了缓存管理菜单的角色会被判 403 导致页面空白。
    // 若需收紧权限，应为「缓存管理」单独建 slug 并同步授权，不能复用。
    public function getRedisBrowserLevel1(Request $request): BaseJsonResponse
    {
        if (!extension_loaded('redis') && !class_exists('\Predis\Client')) {
            return $this->fail('Redis扩展未安装');
        }

        $pattern = $request->query->get('pattern', '*');
        $keys = $this->redisMonitorService->getFirstLevelKeys($pattern);
        
        return $this->success($keys);
    }

    #[Route(path: '/api/core/server/redis/browser/level2', methods: ['GET'], name: 'server.redis.browser.level2')]
    #[Auth(required: true)]
    public function getRedisBrowserLevel2(Request $request): BaseJsonResponse
    {
        if (!extension_loaded('redis') && !class_exists('\Predis\Client')) {
            return $this->fail('Redis扩展未安装');
        }

        $prefix = $request->query->get('prefix', '');
        if (empty($prefix)) {
            return $this->fail('前缀不能为空');
        }

        $keys = $this->redisMonitorService->getSecondLevelKeys($prefix);
        
        return $this->success($keys);
    }

    #[Route(path: '/api/core/server/redis/browser/level3', methods: ['GET'], name: 'server.redis.browser.level3')]
    #[Auth(required: true)]
    public function getRedisBrowserLevel3(Request $request): BaseJsonResponse
    {
        if (!extension_loaded('redis') && !class_exists('\Predis\Client')) {
            return $this->fail('Redis扩展未安装');
        }

        $prefix = $request->query->get('prefix', '');
        if (empty($prefix)) {
            return $this->fail('前缀不能为空');
        }

        $keys = $this->redisMonitorService->getThirdLevelKeys($prefix);
        
        return $this->success($keys);
    }

    #[Route(path: '/api/core/server/redis/browser/key-info', methods: ['GET'], name: 'server.redis.browser.keyInfo')]
    #[Auth(required: true)]
    public function getRedisKeyInfo(Request $request): BaseJsonResponse
    {
        if (!extension_loaded('redis') && !class_exists('\Predis\Client')) {
            return $this->fail('Redis扩展未安装');
        }

        $key = $request->query->get('key', '');
        if (empty($key)) {
            return $this->fail('键名不能为空');
        }

        $info = $this->redisMonitorService->getKeyInfo($key);
        
        return $this->success($info);
    }

    #[Route(path: '/api/core/server/redis/browser/delete', methods: ['DELETE'], name: 'server.redis.browser.delete')]
    #[Auth(required: true, roles: ['admin', 'super_admin'])]
    public function deleteRedisBrowserKey(Request $request): BaseJsonResponse
    {
        if (!extension_loaded('redis') && !class_exists('\Predis\Client')) {
            return $this->fail('Redis扩展未安装');
        }

        $body = $this->parseBody($request);
        $key = $body['key'] ?? '';
        $pattern = $body['pattern'] ?? '';

        if (empty($key) && empty($pattern)) {
            return $this->fail('键名或模式不能为空');
        }

        // 禁止裸 * / 仅由通配符组成的批量删除模式（等效 FLUSHALL，误操作不可恢复）
        $trimmedPattern = trim((string) $pattern);
        if ($trimmedPattern !== '' && preg_match('/^[\*\?\[\]\s]+$/', $trimmedPattern) === 1) {
            return $this->fail('禁止全量通配删除，模式必须包含具体业务前缀');
        }

        try {
            if (!empty($pattern)) {
                // 批量删除
                $count = $this->redisMonitorService->deleteKeysByPattern($pattern);
                return $this->success(['deleted' => $count], "成功删除 {$count} 个键");
            } else {
                // 单个删除
                $result = $this->redisMonitorService->deleteKey($key);
                return $result 
                    ? $this->success([], '删除成功')
                    : $this->fail('删除失败');
            }
        } catch (\Exception $e) {
            return $this->failFromException($e);
        }
    }

    #[Route(path: '/api/core/server/redis/keys', methods: ['GET'], name: 'server.redis.keys')]
    #[Auth(required: true)]
    #[Permission('core:server:redis')]
    public function getRedisKeys(Request $request): BaseJsonResponse
    {
        if (!extension_loaded('redis') && !class_exists('\Predis\Client')) {
            return $this->fail('Redis扩展未安装');
        }

        $pattern = $request->query->get('pattern', '*');

        try {
            // SCAN 遍历加轮次/总量上限：pattern=* 时全量 SCAN 可被用于拖库/DoS
            $keys = $this->redisMonitorService->scanKeys((string) $pattern, 1000);

            return $this->success(['keys' => $keys, 'total' => count($keys)]);
        } catch (\Exception $e) {
            return $this->failFromException($e);
        }
    }

    // ==================== 辅助方法 ====================

    /**
     * @return array<array-key, mixed>
     */
    private function parseBody(Request $request): array
    {
        $body = [];
        $content = $request->getContent();
        if (!empty($content)) {
            $decoded = json_decode($content, true);
            if (is_array($decoded)) {
                $body = $decoded;
            }
        }
        return array_merge($request->request->all(), $body);
    }
}