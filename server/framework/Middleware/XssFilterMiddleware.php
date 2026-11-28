<?php

declare(strict_types=1);

namespace Framework\Middleware;

use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\InputBag;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

class XssFilterMiddleware
{
    private bool $enabled = true;
    private ?\HTMLPurifier $purifier = null;

    /**
     * 允许的标签白名单（可带属性），供 initPurifier 重建使用
     * @var array<int, string>
     */
    private array $allowedHtml = [];

    /**
     * 允许的 CSS 属性白名单
     * @var array<int, string>
     */
    private array $allowedCss = [];

    // 默认不处理的字段，例如密码字段不应被修改
    /** @var array<mixed> */
    private array $except = [
        'password',
        'password_confirmation',
        '_token'
    ];

    /**
    * 构造函数
    *
    * HTMLPurifier 白名单说明：
    * - $allowedHtml 支持两种元素格式：'p'（标签，不允许属性）与
    *   'img[src|alt|width|height]'（标签 + 显式属性白名单）。
    *   显式列出属性（而非 tag[*] 通配）可避免 style 等属性全量放开带来的注入面。
    * - $allowedCss 为 CSS 属性白名单（配合 style 属性使用）。
    * - 仅可包含 HTMLPurifier HTML 模块已定义的标签（未知标签会在定义 setup
    *   时触发 warning，被全局错误处理器升级为异常后会使命名空间锁残留）。
    *
    * @param bool $enabled 是否启用过滤
    * @param array<int, string> $allowedHtml 允许的标签（可带属性白名单），空数组降级为全量 strip_tags
    * @param array<int, string> $allowedCss 允许的 CSS 属性
    */
    public function __construct(bool $enabled = true, array $allowedHtml = [], array $allowedCss = [])
    {
        $this->enabled = $enabled;
        $this->allowedHtml = $allowedHtml;
        $this->allowedCss = $allowedCss;

        // 只有当明确指定了允许的 HTML 标签时，才初始化重型的 Purifier
        $this->initPurifier();
    }

    public function handle(Request $request, callable $next): Response
    {
        if (!$this->enabled) {
            return $next($request);
        }

        // 1. 过滤 GET 参数
        if ($request->query->count() > 0) {
            $request->query = new InputBag($this->filterArray($request->query->all()));
        }

        // 2. 过滤 JSON Body (优先处理，因为 request->all() 可能依赖它)
        $jsonFiltered = $this->filterJsonBody($request);

        // 3. 过滤 POST 参数（JSON 已回写原始 body 并替换 request bag 时跳过，避免双重清洗开销）
        if (!$jsonFiltered && $request->request->count() > 0) {
            $request->request = new InputBag($this->filterArray($request->request->all()));
        }

        // 4. 过滤 FILES
        // 注意：通常不建议直接修改 files bag，因为这涉及到底层文件流
        // 但如果确实要重命名上传的文件名，可以保留此逻辑
        if ($request->files->count() > 0) {
            $filteredFiles = $this->filterFiles($request->files->all());
            $request->files->replace($filteredFiles);
        }

        return $next($request);
    }

    private function filterJsonBody(Request $request): bool
    {
        $contentType = $request->headers->get('Content-Type');
        if ($contentType && str_contains($contentType, 'application/json')) {
            $content = $request->getContent();
            if ($content !== '') {
                $data = json_decode($content, true);
                if (json_last_error() === JSON_ERROR_NONE && is_array($data)) {
                    // 过滤数据
                    $filteredData = $this->filterArray($data);
                    // 将过滤后的数据合并到 request (POST) 中，方便控制器读取
                    // 注意：这里替换了 Json 内容对应的 ParameterBag
                    $request->request->replace($filteredData);

                    // 关键：同步回写原始 body。否则任何直接 getContent()/自行
                    // json_decode 的下游（如 AuthController::login）拿到的仍是
                    // 未清洗的 payload，构成过滤绕过面。
                    $this->rewriteRawContent($request, (string) json_encode($filteredData, JSON_UNESCAPED_UNICODE));
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * 重写 Request 的原始 body 内容
     *
     * Symfony Request 的 $content 为私有属性且 getContent() 有本地缓存，
     * 通过反射替换为过滤后的内容。
     *
     * @param Request $request 当前请求
     * @param string $newContent 过滤后的 JSON 内容
     * @return void
     */
    private function rewriteRawContent(Request $request, string $newContent): void
    {
        try {
            $contentProp = new \ReflectionProperty(Request::class, 'content');
            $contentProp->setAccessible(true);
            $contentProp->setValue($request, $newContent);

            // 重置 contentResource 句柄缓存（若存在），确保后续读取一致
            if (property_exists($request, 'contentResource')) {
                $resourceProp = new \ReflectionProperty(Request::class, 'contentResource');
                $resourceProp->setAccessible(true);
                $resourceProp->setValue($request, null);
            }
        } catch (\ReflectionException $e) {
            // 反射失败时保持原状（不影响主流程，仅记录）
            error_log('[XssFilter] rewriteRawContent failed: ' . $e->getMessage());
        }
    }

    /**
    * @param array<mixed> $files
    * @return array<mixed>
    */
    private function filterFiles(array $files): array
    {
        $filteredFiles = [];
        foreach ($files as $key => $file) {
            if (is_array($file)) {
                $filteredFiles[$key] = $this->filterFiles($file);
            } elseif ($file instanceof UploadedFile) {
                // 清洗文件名
                $sanitizedName = $this->sanitizeFileName($file->getClientOriginalName());
                
                // 只有当文件名发生变化时才重新创建对象，节省开销
                if ($sanitizedName !== $file->getClientOriginalName()) {
                    $filteredFiles[$key] = new UploadedFile(
                        $file->getPathname(),
                        $sanitizedName,
                        $file->getMimeType(),
                        $file->getError(),
                        true
                    );
                } else {
                    $filteredFiles[$key] = $file;
                }
            }
        }
        return $filteredFiles;
    }

    private function sanitizeFileName(string $fileName): string
    {
        $fileName = basename($fileName);
        // 允许 Unicode 字符 (中文等)，只过滤掉控制字符和非法的文件系统字符
        // \p{L} 匹配任何语言的字母，\p{N} 匹配数字
        // 也可以简单地只过滤掉危险字符： / \ : * ? " < > |
        $fileName = preg_replace('/[^\p{L}\p{N}\.\-\_\(\)\s]/u', '', $fileName);
        
        // 限制长度，防止文件名过长
        return mb_substr($fileName, 0, 255);
    }

    /**
    * @param array<mixed> $data
    * @return array<mixed>
    */
    private function filterArray(array $data): array
    {
        $clean = [];
        foreach ($data as $key => $value) {
            // 跳过不需要过滤的字段（如 password）
            if (in_array($key, $this->except, true)) {
                $clean[$key] = $value;
                continue;
            }

            if (is_array($value)) {
                $clean[$key] = $this->filterArray($value);
            } elseif (is_string($value)) {
                $clean[$key] = $this->sanitize($value);
            } else {
                $clean[$key] = $value;
            }
        }
        return $clean;
    }

    /**
     * 核心清洗逻辑
     */
    private function sanitize(string $input): string
    {
        // 1. 如果配置了 Purifier (允许部分 HTML)，则使用它
        if ($this->purifier) {
            return $this->purifyWithFallback($input);
        }

        // 2. 如果没有配置允许的 HTML，则默认视为纯文本
        // 策略：彻底移除标签，保留内容。
        // 不做 htmlspecialchars，防止双重转义。
        $input = strip_tags($input);

        // 3. 移除不可见的控制字符 (ASCII 0-31, 127)，保留换行符
        // 这种过滤是安全的，可以防止一些二进制注入或截断攻击
        $input = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $input);

        return trim((string) $input);
    }

    /**
     * 执行 HTMLPurifier 净化（带故障降级）
     *
     * 关键背景：HTMLPurifier 定义 setup 期间 HTML 命名空间会被锁定，
     * setup 内部的 E_USER_WARNING（如白名单含未定义标签）若被全局错误
     * 处理器升级为异常，会跳过 Config::getDefinition() 的 lock 复位，
     * 常驻进程下 lock 残留导致后续所有 purify 抛 "Cannot get value of
     * namespace Core when lock for HTML is active"。
     *
     * 防御三层：
     * - 局部 error handler 吞掉 HTMLPurifier 内部的 warning/notice；
     * - 失败时重建 Purifier 实例（新 config 对象无锁残留）重试一次；
     * - 仍失败则降级为 strip_tags 纯文本净化，保证请求不被 500。
     *
     * @param string $input 原始字符串
     * @return string 净化后的字符串
     */
    private function purifyWithFallback(string $input): string
    {
        // 局部吞掉 HTMLPurifier 内部的 warning/notice/not-deprecated，
        // 防止框架全局错误处理器将其升级为异常（返回 true 表示已处理）
        set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
            return true;
        }, E_WARNING | E_NOTICE | E_USER_WARNING | E_USER_NOTICE | E_DEPRECATED | E_USER_DEPRECATED);

        try {
            return (string) $this->purifier->purify($input);
        } catch (\Throwable $first) {
            // 常驻进程下 config 对象可能带锁残留：销毁重建后重试一次
            try {
                $this->initPurifier();
                if ($this->purifier !== null) {
                    return (string) $this->purifier->purify($input);
                }
            } catch (\Throwable $second) {
                // 重试仍失败，走最终降级
            }
            error_log('[XssFilter] HTMLPurifier 净化失败已降级 strip_tags: ' . $first->getMessage());
            return htmlspecialchars(strip_tags($input), ENT_QUOTES, 'UTF-8');
        } finally {
            restore_error_handler();
        }
    }

    /**
     * 初始化（或重建）HTMLPurifier 实例
     *
     * 使用构造时保存的 allowedHtml/allowedCss 白名单；重建会创建全新的
     * Config 对象，不携带任何命名空间锁残留。
     * HTML.Allowed 为空时不初始化重型 Purifier（纯文本 strip_tags 路径）。
     *
     * @return void
     */
    private function initPurifier(): void
    {
        // HTML.Allowed 为空时不初始化重型 Purifier（纯文本 strip_tags 路径）
        if (!$this->enabled || empty($this->allowedHtml)) {
            $this->purifier = null;
            return;
        }

        $config = \HTMLPurifier_Config::createDefault();
        $config->set('Cache.SerializerPath', sys_get_temp_dir());
        // 显式「标签+属性」白名单：原实现 tag[*] 通配放开该标签全部已知属性
        $config->set('HTML.Allowed', implode(',', $this->allowedHtml));
        if ($this->allowedCss !== []) {
            $config->set('CSS.AllowedProperties', implode(',', $this->allowedCss));
        }
        // 允许常见协议
        $config->set('URI.AllowedSchemes', ['http' => true, 'https' => true, 'mailto' => true]);
        $this->purifier = new \HTMLPurifier($config);
    }
}