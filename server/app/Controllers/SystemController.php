<?php

declare(strict_types=1);

/**
 * 系统通用控制器
 *
 * @package App\Controllers
 * @author  Genie
 * @date    2026-03-20
 */

namespace App\Controllers;

use App\Services\SysUserService;
use App\Services\LoginLogService;
use App\Services\OperationLogService;
use App\Services\SysAttachmentService;
use App\Services\SysDictService;
use App\Services\ServerMonitorService;
use App\Services\RedisMonitorService;
use Framework\Basic\BaseController;
use Framework\Basic\BaseJsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Framework\Attributes\Route;
use Framework\Attributes\Auth;
use Framework\Attributes\Permission;

/**
 * SystemController 系统通用控制器
 *
 * 处理登录日志、操作日志、验证码、上传等接口
 */
class SystemController extends BaseController
{
    /**
     * 用户服务
     * @var SysUserService
     * @return mixed
     */
    protected SysUserService $userService;

    /**
     * 登录日志服务
     * @var LoginLogService
     * @return mixed
     */
    protected LoginLogService $loginLogService;

    /**
     * 操作日志服务
     * @var OperationLogService
     * @return mixed
     */
    protected OperationLogService $operationLogService;

    /**
     * 附件服务
     * @var SysAttachmentService
     * @return mixed
     */
    protected SysAttachmentService $attachmentService;

    /**
     * 字典服务
     * @var SysDictService
     * @return mixed
     */
    protected SysDictService $dictService;

    /**
     * 服务器监控服务
     * @var ServerMonitorService
     * @return mixed
     */
    protected ServerMonitorService $serverMonitorService;

    /**
     * Redis 监控服务
     * @var RedisMonitorService
     * @return mixed
     */
    protected RedisMonitorService $redisMonitorService;

    /**
     * 初始化
     */
    protected function initialize(): void
    {
        $this->userService = new SysUserService();
        $this->loginLogService = new LoginLogService();
        $this->operationLogService = new OperationLogService();
        $this->attachmentService = new SysAttachmentService();
        $this->dictService = new SysDictService();
        $this->serverMonitorService = new ServerMonitorService();
        $this->redisMonitorService = new RedisMonitorService();
    }

    /**
     * 获取验证码
     *
     * 存储：Redis + bcrypt（key: {captcha.prefix}:{uuid}），与登录校验第一通道
     * Framework\Utils\Captcha::check() 完全对齐——原实现写 PHP Session，但框架
     * 从未给 Request 附加 Session（hasSession() 恒 false），导致验证码从未被
     * 真正存储，登录校验恒失败。
     *
     * 响应结构不变：{uuid, image(base64 data URI)}，前端无需改动。
     *
     * @param Request $request 请求对象
     * @return BaseJsonResponse
     */
    #[Route(path: '/api/core/captcha', methods: ['GET'], name: 'system.captcha')]
    public function captcha(Request $request): BaseJsonResponse
    {
        // 使用 PHP 内置的 GD 库生成验证码（TTF 大字号渲染）
        $captcha = $this->generateCaptcha();

        // Redis + bcrypt 存储：check 侧 mb_strtolower 后校验，此处存储口径一致
        $prefix = (string) (config('captcha.captcha.prefix', 'captcha') ?: 'captcha');
        $expire = (int) (config('captcha.captcha.expire', 300) ?: 300);

        app('redis')->setex(
            $prefix . ':' . $captcha['key'],
            $expire,
            password_hash(mb_strtolower($captcha['code'], 'UTF-8'), PASSWORD_BCRYPT)
        );

        return $this->success([
            'uuid' => $captcha['key'],
            'image' => 'data:image/png;base64,' . base64_encode($captcha['image'])
        ]);
    }

    /**
     * 生成验证码
     *
     * 可读性设计：TTF 大号字符（画布高的 ~55%）+ 干扰线垫底（字符绘制在线之上）
     * + 轻微旋转/位移抖动；替代原内置 5 号小字体（13px）+ 压字干扰线的组合。
     *
     * @return array<array-key, mixed>
     */
    protected function generateCaptcha(): array
    {
        $width = 140;
        $height = 44;
        $length = 4;

        $image = imagecreatetruecolor($width, $height);
        $bgColor = imagecolorallocate($image, 255, 255, 255);
        imagefill($image, 0, 0, $bgColor);

        // 生成随机验证码（CSPRNG：rand() 可预测会降低验证码强度）
        $code = '';
        $chars = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZ';
        $charCount = strlen($chars);
        for ($i = 0; $i < $length; $i++) {
            $code .= $chars[random_int(0, $charCount - 1)];
        }

        // 1. 干扰线垫底：先画线再画字符（原实现线压在字上导致难辨认），减量并调淡
        for ($i = 0; $i < 3; $i++) {
            $lineColor = imagecolorallocate($image, random_int(190, 225), random_int(190, 225), random_int(190, 225));
            imageline(
                $image,
                random_int(0, (int) ($width / 3)),
                random_int(0, $height),
                random_int((int) ($width / 2), $width),
                random_int(0, $height),
                $lineColor
            );
        }

        // 2. 大号 TTF 字符：随机字体 + 轻微旋转 + 轻微纵向抖动
        $ttfDir = BASE_PATH . '/config/assets/ttfs/';
        $ttfs = is_dir($ttfDir) ? array_values(array_filter(
            (array) scandir($ttfDir),
            static fn(string $f): bool => str_ends_with($f, '.ttf') || str_ends_with($f, '.otf')
        )) : [];

        // 字符布局：均匀分布在整个画布宽度
        $fontSize = 24;
        $slot = (int) ($width / $length);
        for ($i = 0; $i < $length; $i++) {
            $textColor = imagecolorallocate(
                $image,
                random_int(20, 110),
                random_int(20, 110),
                random_int(20, 150)
            );
            $angle = random_int(-10, 10);
            $x = (int) ($i * $slot + $slot * 0.18);
            $y = (int) ($height * 0.72 + random_int(-3, 3));

            if ($ttfs !== []) {
                $fontFile = $ttfDir . $ttfs[random_int(0, count($ttfs) - 1)];
                imagettftext($image, $fontSize, $angle, $x, $y, $textColor, $fontFile, $code[$i]);
            } else {
                // 无 TTF 资源时回退内置字体（放大有限，但保持可读布局）
                imagestring($image, 5, $x, (int) ($height / 2 - 7), $code[$i], $textColor);
            }
        }

        // 3. 少量浅色噪点（不压字符，仅增加纹理）
        for ($i = 0; $i < 40; $i++) {
            $dotColor = imagecolorallocate($image, random_int(200, 240), random_int(200, 240), random_int(200, 240));
            imagesetpixel($image, random_int(0, $width - 1), random_int(0, $height - 1), $dotColor);
        }

        // 将图像转换为字符串
        ob_start();
        imagepng($image);
        $imageData = ob_get_clean();
        unset($image);

        return [
            'code' => $code,
            // key 使用 CSPRNG 随机数：原 md5(code.time()) 可被预测/枚举，存在撞库风险
            'key' => bin2hex(random_bytes(16)),
            'image' => $imageData
        ];
    }

    /**
     * 获取登录日志列表
     *
     * @param Request $request 请求对象
     * @return BaseJsonResponse
     */
    #[Route(path: '/api/core/system/getLoginLogList', methods: ['GET'], name: 'system.loginLogList')]
    #[Auth(required: true)]
    #[Permission(['core:logs:login'])]
    public function getLoginLogList(Request $request): BaseJsonResponse
    {
        $operator = $this->getOperatorId($request);

        $params = [
            'page' => (int)$this->input('page', 1, true ,$request),
            'limit' => (int)$this->input('limit', 5 , true ,$request),
            'username' => $this->input('username', '', true ,$request),
            'login_status' => $this->input('login_status', '', true ,$request),
            'start_time' => $this->input('start_time', '', true ,$request),
            'end_time' => $this->input('end_time', '', true ,$request),
        ];

        $result = $this->loginLogService->getPageList($params);

        return $this->success($result);
    }

    /**
     * 获取操作日志列表
     *
     * @param Request $request 请求对象
     * @return BaseJsonResponse
     */
    #[Route(path: '/api/core/system/getOperationLogList', methods: ['GET'], name: 'system.operationLogList')]
    #[Auth(required: true)]
    #[Permission(['core:logs:Oper'])]
    public function getOperationLogList(Request $request): BaseJsonResponse
    {
        $params = [
            'page' => (int)$this->input('page', 1 , true ,$request),
            'limit' => (int)$this->input('limit', 5 , true ,$request),
            'username' => $this->input('username', '', true ,$request),
            'module' => $this->input('module', '', true ,$request),
            'business_type' => $this->input('business_type', '', true ,$request),
            'status' => $this->input('status', '', true ,$request),
            'start_time' => $this->input('start_time', '', true ,$request),
            'end_time' => $this->input('end_time', '', true ,$request),
        ];
        $operator = $this->getOperatorId($request);

        $result = $this->operationLogService->getPageList($params);

        return $this->success($result);
    }

    /**
     * 上传图片
     *
     * @param Request $request 请求对象
     * @return BaseJsonResponse
     */
    #[Route(path: '/api/core/system/uploadImage', methods: ['POST'], name: 'system.uploadImage')]
    #[Auth(required: true)]
    public function uploadImage(Request $request): BaseJsonResponse
    {
        $file = $request->files->get('file');
        $categoryId = (int)$this->input('category_id', 1);

        if (!$file) {
            return $this->fail('请选择要上传的文件');
        }

        $operator = $this->getOperatorId($request);

        try {
            $result = $this->attachmentService->upload($file, $categoryId, $operator, 'image');
            return $this->success($result, '上传成功');
        } catch (\Exception $e) {
            error_log($e->getMessage());
            return $this->failFromException($e);
        }
    }

    /**
     * 上传文件
     *
     * @param Request $request 请求对象
     * @return BaseJsonResponse
     */
    #[Route(path: '/api/core/system/uploadFile', methods: ['POST'], name: 'system.uploadFile')]
    #[Auth(required: true)]
    public function uploadFile(Request $request): BaseJsonResponse
    {
        $file = $request->files->get('file');
        $categoryId = (int)$this->input('category_id', 0);

        if (!$file) {
            return $this->fail('请选择要上传的文件');
        }

        $operator = $this->getOperatorId($request);

        try {
            $result = $this->attachmentService->upload($file, $categoryId, $operator, 'file');
            return $this->success($result, '上传成功');
        } catch (\Exception $e) {
            return $this->failFromException($e);
        }
    }

    /**
     * 切片上传（真分片：落盘 + 收齐合并 + md5 校验）
     *
     * 前端 sa-chunk-upload 组件参数：file(分片)/hash(整文件md5)/index(0起)/total/name/ext/size/type。
     * 兼容旧参数名 file_hash/file_name/file_size/chunk_number/total_chunks。
     * 中间分片响应 uploaded=false 并带 received_chunks/total_chunks 供续传；
     * 最后一片合并后走 SysAttachmentService 现有校验/落库，uploaded=true 且带 file_info。
     *
     * @param Request $request 请求对象
     * @return BaseJsonResponse
     */
    #[Route(path: '/api/core/system/chunkUpload', methods: ['POST'], name: 'system.chunkUpload')]
    #[Auth(required: true)]
    public function chunkUpload(Request $request): BaseJsonResponse
    {
        // 兼容前端新参数名与历史参数名（旧 chunk_number 为 1 起，index 为 0 起）
        $rawIndex = $this->input('index', null, false, $request);
        if ($rawIndex === null || $rawIndex === '') {
            $chunkIndex = max(0, (int) $this->input('chunk_number', 1, false, $request) - 1);
        } else {
            $chunkIndex = (int) $rawIndex;
        }
        $totalChunks = (int) $this->input('total', (int) $this->input('total_chunks', 0, false, $request), false, $request);
        $fileHash    = strtolower(trim((string) $this->input('hash', $this->input('file_hash', '', false, $request), false, $request)));
        $fileName    = (string) $this->input('name', $this->input('file_name', '', false, $request), false, $request);
        $categoryId  = (int) $this->input('category_id', 0);

        $file = $request->files->get('file');
        if (!$file instanceof \Symfony\Component\HttpFoundation\File\UploadedFile) {
            return $this->fail('请选择要上传的文件');
        }

        // 参数校验：md5 格式（防路径穿越）、索引范围、总量上限
        if (preg_match('/^[a-f0-9]{32}$/', $fileHash) !== 1) {
            return $this->fail('无效的文件哈希');
        }
        if ($totalChunks < 1 || $totalChunks > 1000) {
            return $this->fail('分片总数非法');
        }
        if ($chunkIndex < 0 || $chunkIndex >= $totalChunks) {
            return $this->fail('分片索引越界');
        }

        $operator = $this->getOperatorId($request);
        $chunkDir = BASE_PATH . '/storage/tmp/chunks/' . $fileHash;

        try {
            if (!is_dir($chunkDir) && !mkdir($chunkDir, 0755, true) && !is_dir($chunkDir)) {
                return $this->fail('创建分片目录失败');
            }

            // 1. 落盘当前分片（以分片内容 md5 命名，幂等可重传）
            $chunkData = file_get_contents($file->getRealPath() ?: '');
            if ($chunkData === false) {
                return $this->fail('读取分片失败');
            }
            file_put_contents($chunkDir . '/' . $chunkIndex . '.part', $chunkData, LOCK_EX);

            // 2. 统计已收到的分片
            $received = glob($chunkDir . '/*.part') ?: [];
            if (count($received) < $totalChunks) {
                return $this->success([
                    'chunk_number'   => $chunkIndex + 1,
                    'total_chunks'   => $totalChunks,
                    'received_chunks' => count($received),
                    'uploaded'       => false,
                ], sprintf('分片 %d/%d 接收成功', count($received), $totalChunks));
            }

            // 3. 收齐：按索引顺序合并
            $mergedPath = $chunkDir . '/merged_' . $fileHash;
            $merged = fopen($mergedPath, 'wb');
            if ($merged === false) {
                return $this->fail('创建合并文件失败');
            }
            for ($i = 0; $i < $totalChunks; $i++) {
                $part = $chunkDir . '/' . $i . '.part';
                if (!is_file($part)) {
                    fclose($merged);
                    return $this->success([
                        'chunk_number'    => $chunkIndex + 1,
                        'total_chunks'    => $totalChunks,
                        'received_chunks' => count($received),
                        'uploaded'        => false,
                    ], sprintf('分片 %d 缺失，等待续传', $i + 1));
                }
                $data = file_get_contents($part);
                if ($data === false) {
                    fclose($merged);
                    return $this->fail('读取分片失败');
                }
                fwrite($merged, $data);
            }
            fclose($merged);

            // 4. 整文件 md5 校验（分片传输完整性）
            $actualHash = md5_file($mergedPath);
            if ($actualHash !== $fileHash) {
                // 校验失败：清理分片与合并文件，要求整体重传
                @unlink($mergedPath);
                foreach (glob($chunkDir . '/*.part') ?: [] as $partFile) {
                    @unlink($partFile);
                }
                return $this->fail('文件校验失败（分片不完整或损坏），请重新上传');
            }

            // 5. 走附件服务校验/落库（test 模式 UploadedFile 指向合并文件）
            $uploadedFile = new \Symfony\Component\HttpFoundation\File\UploadedFile(
                $mergedPath,
                $fileName !== '' ? $fileName : ($fileHash . '.bin'),
                null,
                null,
                true
            );
            $result = $this->attachmentService->upload($uploadedFile, $categoryId, $operator, 'file');

            // 6. 清理分片临时目录
            foreach (glob($chunkDir . '/*.part') ?: [] as $partFile) {
                @unlink($partFile);
            }
            @unlink($mergedPath);
            @rmdir($chunkDir);

            return $this->success([
                'chunk_number'    => $totalChunks,
                'total_chunks'    => $totalChunks,
                'received_chunks' => $totalChunks,
                'file_info'       => $result,
                'uploaded'        => true,
            ], '上传成功');
        } catch (\Exception $e) {
            return $this->failFromException($e);
        }
    }

    /**
     * 获取资源分类
     *
     * @param Request $request 请求对象
     * @return BaseJsonResponse
     */
    #[Route(path: '/api/core/system/getResourceCategory', methods: ['GET'], name: 'system.getResourceCategory')]
    #[Auth(required: true)]
    #[Permission(['core:system:resource', 'core:attachment:index'], mode: 'OR')]
    public function getResourceCategory(Request $request): BaseJsonResponse
    {
        $params = [
            'category_name' => $this->input('category_name', ''),
            'status' => $this->input('status', ''),
        ];

        $result = $this->attachmentService->getCategoryList($params);

        return $this->success($result);
    }

    /**
     * 获取资源列表
     *
     * @param Request $request 请求对象
     * @return BaseJsonResponse
     */
    #[Route(path: '/api/core/system/getResourceList', methods: ['GET'], name: 'system.getResourceList')]
    #[Auth(required: true)]
    #[Permission(['core:system:resource', 'core:attachment:index'], mode: 'OR')]
    public function getResourceList(Request $request): BaseJsonResponse
    {
        $params = [
            'page' => (int)$this->input('page', 1 , true ,$request),
            'limit' => (int)$this->input('limit', 20 , true ,$request),
            'category_id' => $this->input('category_id', '' , true ,$request),
            'origin_name' => $this->input('origin_name', $this->input('object_name', '', true, $request) , true ,$request),
            'file_ext' => $this->input('file_ext', '' , true ,$request),
        ];

        $result = $this->attachmentService->getList($params);

        return $this->success($result);
    }

    /**
     * 获取用户列表（用于 Auth 中的接口）
     *
     * @param Request $request 请求对象
     * @return BaseJsonResponse
     */
    #[Route(path: '/api/core/system/getUserList', methods: ['GET'], name: 'system.getUserList')]
    #[Auth(required: true)]
    #[Permission(['core:system:user', 'core:user:index'], mode: 'OR')]
    public function getUserList(Request $request): BaseJsonResponse
    {
        $params = [
            'page' => (int)$this->input('page', 1),
            'limit' => (int)$this->input('limit', 5),
            'keyword' => $this->input('keyword', ''),
            'username' => $this->input('username', ''),
            'status' => $this->input('status', ''),
            'dept_id' => $this->input('dept_id', ''),
        ];

        $result = $this->userService->getList($params);

        return $this->success($result);
    }

    /**
     * 获取用户下拉选择列表（专用于组件）
     *
     * @param Request $request 请求对象
     * @return BaseJsonResponse
     */
    #[Route(path: '/api/core/system/getUserSelectorList', methods: ['GET'], name: 'system.getUserSelectorList')]
    #[Auth(required: true)]
    public function getUserSelectorList(Request $request): BaseJsonResponse
    {
        $params = [
            'page' => (int)$this->input('page', 1, true, $request),
            'limit' => (int)$this->input('limit', 5, true, $request),
            'keyword' => $this->input('keyword', '', true, $request),
            'status' => $this->input('status', '', true, $request),
        ];

        $result = $this->userService->getSelectorList($params);

        return $this->success($result);
    }

    /**
     * 获取所有字典数据
     *
     * @param Request $request 请求对象
     * @return BaseJsonResponse
     */
    #[Route(path: '/api/core/system/dictAll', methods: ['GET'], name: 'system.dictAll')]
    #[Auth(required: true)]
    public function dictAll(Request $request): BaseJsonResponse
    {
        $result = $this->dictService->getAllData();

        return $this->success($result);
    }

    /**
     * 清理所有缓存
     *
     * @param Request $request 请求对象
     * @return BaseJsonResponse
     */
    #[Route(path: '/api/core/system/clearAllCache', methods: ['GET'], name: 'system.clearAllCache')]
    #[Auth(required: true)]
    #[Permission('core:server:cache')]
    public function clearAllCache(Request $request): BaseJsonResponse
    {
        try {

            // 清理文件缓存
            $cacheDir = BASE_PATH . '/storage/cache';
            if (is_dir($cacheDir)) {
                $files = glob($cacheDir . '/*');
                foreach ($files as $file) {
                    if (is_file($file)) {
                        unlink($file);
                    }
                }
            }

            return $this->success([], '缓存清理成功');
        } catch (\Exception $e) {
            return $this->failFromException($e);
        }
    }

    /**
     * 获取操作人ID
     *
     * @param Request $request 请求对象
     * @return int
     */
    protected function getOperatorId(Request $request): int
    {
        $user = $request->attributes->get('user');
        return $user['id'] ?? 0;
    }

    // ==================== 服务器监控 ====================

    /**
     * 服务监控
     *
     * @param Request $request 请求对象
     * @return BaseJsonResponse
     */
    #[Route(path: '/api/core/server/monitor', methods: ['GET'], name: 'system.serverMonitor')]
    #[Auth(required: true)]
    #[Permission(['core:server:monitor'])]
    public function monitor(Request $request): BaseJsonResponse
    {
        $result = $this->serverMonitorService->getServerInfo();
        return $this->success($result);
    }

    /**
     * 缓存列表
     *
     * @param Request $request 请求对象
     * @return BaseJsonResponse
     */
    #[Route(path: '/api/core/server/cache', methods: ['GET'], name: 'system.serverCache')]
    #[Auth(required: true)]
    #[Permission(['core:server:cache'])]
    public function cache(Request $request): BaseJsonResponse
    {
        $result = $this->serverMonitorService->getCacheInfo();
        return $this->success($result);
    }

    /**
     * 清理缓存
     *
     * @param Request $request 请求对象
     * @return BaseJsonResponse
     */
    #[Route(path: '/api/core/server/clear', methods: ['POST'], name: 'system.serverClear')]
    #[Auth(required: true)]
    #[Permission(['core:server:clear'])]
    public function clearServerCache(Request $request): BaseJsonResponse
    {
        $result = $this->serverMonitorService->clearCache();
        return $this->success($result);
    }

    // ==================== Redis 监控 ====================

    /**
     * Redis 信息
     *
     * @param Request $request 请求对象
     * @return BaseJsonResponse
     */
    #[Route(path: '/api/core/redis/info', methods: ['GET'], name: 'system.redisInfo')]
    #[Auth(required: true)]
    #[Permission('core:server:monitor')]
    public function redisInfo(Request $request): BaseJsonResponse
    {
        $result = $this->redisMonitorService->getRedisInfo();
        return $this->success($result);
    }

    /**
     * Redis 操作列表
     *
     * @param Request $request 请求对象
     * @return BaseJsonResponse
     */
    #[Route(path: '/api/core/redis/operations', methods: ['GET'], name: 'system.redisOperations')]
    #[Auth(required: true)]
    #[Permission('core:server:monitor')]
    public function redisOperations(Request $request): BaseJsonResponse
    {
        $result = $this->redisMonitorService->getOperations();
        return $this->success($result);
    }

    /**
     * Redis 键值列表
     *
     * @param Request $request 请求对象
     * @return BaseJsonResponse
     */
    #[Route(path: '/api/core/redis/keys', methods: ['GET'], name: 'system.redisKeys')]
    #[Auth(required: true, roles: ['admin', 'super_admin'])]
    public function redisKeys(Request $request): BaseJsonResponse
    {
        $pattern = $this->input('pattern', '*');
        $result = $this->redisMonitorService->getKeys($pattern);
        return $this->success($result);
    }

    /**
     * 删除 Redis 键
     *
     * @param Request $request 请求对象
     * @return BaseJsonResponse
     */
    #[Route(path: '/api/core/redis/deleteKeys', methods: ['DELETE'], name: 'system.redisDeleteKeys')]
    #[Auth(required: true, roles: ['admin', 'super_admin'])]
    public function deleteRedisKeys(Request $request): BaseJsonResponse
    {
        $keys = $this->input('keys', []);
        $result = $this->redisMonitorService->deleteKeys($keys);
        return $this->success($result);
    }

    // ==================== 控制台统计 ====================

    /**
     * 基础数据统计（用户数、附件数、登录数、操作数）
     *
     * @param Request $request 请求对象
     * @return BaseJsonResponse
     */
    #[Route(path: '/api/core/system/statistics', methods: ['GET'], name: 'system.statistics')]
    #[Auth(required: true)]
    #[Permission(['core:logs:login'])]
    public function statistics(Request $request): BaseJsonResponse
    {
        $userCount    = \App\Models\SysUser::count();
        $attachCount  = \App\Models\SysAttachment::count();
        $loginCount   = \App\Models\SysLoginLog::count();
        $operateCount = \App\Models\SysOperationLog::count();

        return $this->success([
            'user'    => $userCount,
            'attach'  => $attachCount,
            'login'   => $loginCount,
            'operate' => $operateCount,
        ]);
    }

    /**
     * 近30天每日登录折线图数据
     *
     * @param Request $request 请求对象
     * @return BaseJsonResponse
     */
    #[Route(path: '/api/core/system/loginChart', methods: ['GET'], name: 'system.loginChart')]
    #[Auth(required: true)]
    #[Permission(['core:logs:login'])]
    public function loginChart(Request $request): BaseJsonResponse
    {
        $days = 30;
        $loginDate  = [];
        $loginCount = [];

        for ($i = $days - 1; $i >= 0; $i--) {
            $date = date('Y-m-d', strtotime("-{$i} days"));
            $count = \App\Models\SysLoginLog::whereDate('login_time', $date)->count();
            $loginDate[]  = $date;
            $loginCount[] = $count;
        }

        return $this->success([
            'login_date'  => $loginDate,
            'login_count' => $loginCount,
        ]);
    }

    /**
     * 近12个月登录柱状图数据
     *
     * @param Request $request 请求对象
     * @return BaseJsonResponse
     */
    #[Route(path: '/api/core/system/loginBarChart', methods: ['GET'], name: 'system.loginBarChart')]
    #[Auth(required: true)]
    #[Permission(['core:logs:login'])]
    public function loginBarChart(Request $request): BaseJsonResponse
    {
        $months = 12;
        $loginMonth = [];
        $loginCount = [];

        for ($i = $months - 1; $i >= 0; $i--) {
            $month      = date('Y-m', strtotime("-{$i} months"));
            $startDate  = $month . '-01';
            $endDate    = date('Y-m-t', strtotime($startDate));
            $count = \App\Models\SysLoginLog::where('login_time', '>=', $startDate . ' 00:00:00')
                ->where('login_time', '<=', $endDate . ' 23:59:59')
                ->count();
            $loginMonth[] = $month;
            $loginCount[] = $count;
        }

        return $this->success([
            'login_month' => $loginMonth,
            'login_count' => $loginCount,
        ]);
    }
}