<?php

declare(strict_types=1);

/**
 * 富文本内容净化器
 *
 * 用于 AI 生成内容、富文本编辑器内容等不可信 HTML 的入库前净化。
 * 基于 HTMLPurifier 白名单策略，剥除脚本、事件属性、危险协议等 XSS 向量。
 *
 * 全局 XssFilterMiddleware 只清洗 HTTP 入参，AI 输出等旁路内容
 * 必须在业务写路径调用本类净化，防止存储型 XSS。
 *
 * @package App\Common
 */

namespace App\Common;

final class RichTextSanitizer
{
    /**
     * HTMLPurifier 实例（常驻进程内复用，无请求态数据，可安全缓存）
     *
     * @var \HTMLPurifier|null
     */
    private static ?\HTMLPurifier $purifier = null;

    /**
     * 净化富文本 HTML（保留安全标签白名单）
     *
     * 三层防御：
     * - 局部 error handler 吞掉 HTMLPurifier 内部 warning/notice（防全局
     *   错误处理器升级为异常导致命名空间锁残留）；
     * - 失败时重建 Purifier 实例（新 config 无锁残留）重试一次；
     * - 仍失败则降级 strip_tags，保证请求不被 500。
     *
     * @param string|null $html 原始富文本内容
     * @return string 净化后的 HTML，输入为空时返回空字符串
     */
    public static function sanitize(?string $html): string
    {
        if ($html === null || trim($html) === '') {
            return '';
        }

        $purifier = self::resolvePurifier();
        if ($purifier === null) {
            // 降级策略：Purifier 不可用时彻底剥除标签并转义
            return htmlspecialchars(strip_tags($html), ENT_QUOTES, 'UTF-8');
        }

        // 局部吞掉 HTMLPurifier 内部的 warning/notice（返回 true 表示已处理）
        set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
            return true;
        }, E_WARNING | E_NOTICE | E_USER_WARNING | E_USER_NOTICE | E_DEPRECATED | E_USER_DEPRECATED);

        try {
            return (string) $purifier->purify($html);
        } catch (\Throwable $first) {
            // 常驻进程下 config 可能带命名空间锁残留：销毁重建后重试一次
            self::$purifier = null;
            try {
                $rebuilt = self::resolvePurifier();
                if ($rebuilt !== null) {
                    return (string) $rebuilt->purify($html);
                }
            } catch (\Throwable $second) {
                // 重试仍失败，走最终降级
            }
            error_log('[RichTextSanitizer] HTMLPurifier 净化失败已降级 strip_tags: ' . $first->getMessage());
            return htmlspecialchars(strip_tags($html), ENT_QUOTES, 'UTF-8');
        } finally {
            restore_error_handler();
        }
    }

    /**
     * 净化纯文本字段（标题/描述/关键词等）
     *
     * 剥除全部 HTML 标签，不做转义（入库原文，展示转义由前端/模板负责）。
     *
     * @param string|null $text 原始文本
     * @return string 净化后的纯文本
     */
    public static function sanitizeText(?string $text): string
    {
        if ($text === null) {
            return '';
        }

        return trim(strip_tags($text));
    }

    /**
     * 解析 HTMLPurifier 实例（懒加载 + 单例）
     *
     * 白名单仅包含 HTMLPurifier HTML 模块已定义的标签（HTML 4.01 集 + Legacy）。
     * 未知标签（如 video/audio/figure 等 HTML5 标签）会在定义 setup 时触发
     * E_USER_WARNING，被全局错误处理器升级为异常后会使 HTML 命名空间锁残留
     * （常驻进程下后续所有 purify 抛 "lock for HTML is active"），因此不可加入。
     *
     * @return \HTMLPurifier|null 扩展未安装时返回 null
     */
    private static function resolvePurifier(): ?\HTMLPurifier
    {
        if (!class_exists(\HTMLPurifier::class)) {
            return null;
        }

        if (self::$purifier === null) {
            $config = \HTMLPurifier_Config::createDefault();

            // 富文本标签白名单：面向文章正文场景
            $config->set('HTML.Allowed', implode(',', [
                'p', 'br', 'hr', 'b', 'strong', 'i', 'em', 'u', 's', 'strike',
                'blockquote', 'pre', 'code', 'sup', 'sub',
                'h1', 'h2', 'h3', 'h4', 'h5', 'h6',
                'ul', 'ol', 'li',
                'table', 'thead', 'tbody', 'tfoot', 'tr', 'td', 'th', 'caption',
                'img[src|alt|width|height]',
                'a[href|title|target|rel]',
                'span[style]', 'div[style]',
            ]));

            $config->set('Attr.AllowedFrameTargets', ['_blank', '_self']);

            // CSS 白名单：仅保留排版类属性
            $config->set('CSS.AllowedProperties', implode(',', [
                'text-align', 'font-weight', 'font-style', 'text-decoration',
                'color', 'background-color', 'font-size', 'line-height',
                'margin', 'margin-left', 'margin-right', 'padding',
                'width', 'height', 'float', 'border', 'border-collapse',
            ]));

            // URI 协议白名单：禁用 data:/javascript: 等危险协议
            $config->set('URI.AllowedSchemes', [
                'http' => true,
                'https' => true,
            ]);

            // 序列化缓存目录：避免每次请求重建定义（目录不可用时 Purifier 自动降级为不缓存）
            $cachePath = BASE_PATH . '/storage/cache/htmlpurifier';
            if (!is_dir($cachePath)) {
                @mkdir($cachePath, 0755, true);
            }
            if (is_dir($cachePath) && is_writable($cachePath)) {
                $config->set('Cache.SerializerPath', $cachePath);
            }

            self::$purifier = new \HTMLPurifier($config);
        }

        return self::$purifier;
    }
}
