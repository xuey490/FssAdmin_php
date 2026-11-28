<?php

declare(strict_types=1);

/**
 * 客户端 IP 解析器
 *
 * 统一信任策略：仅当 config/security.php 配置了 trusted_proxies 时，
 * 才信任 CF-Connecting-IP / X-Forwarded-For / X-Real-IP 转发头（且逐值
 * filter_var 校验）；否则一律回退 getClientIp()（REMOTE_ADDR），
 * 杜绝伪造转发头污染登录日志/审计 IP。
 *
 * @package Framework\Utils
 */

namespace Framework\Utils;

final class ClientIpResolver
{
    /**
     * 解析客户端真实 IP
     *
     * @param \Symfony\Component\HttpFoundation\Request $request 当前请求
     * @return string 客户端 IP（无法确定时返回 'unknown'）
     */
    public static function resolve(\Symfony\Component\HttpFoundation\Request $request): string
    {
        $trustedProxies = self::getTrustedProxies();

        // 未配置可信代理：转发头一律不信任（直连场景下 REMOTE_ADDR 即真实来源）
        if ($trustedProxies === []) {
            return (string) ($request->getClientIp() ?? 'unknown');
        }

        // 已配置可信代理：仅当直连 IP 在可信列表内才采信转发头
        $remoteAddr = (string) ($request->server->get('REMOTE_ADDR') ?? '');
        if (!in_array($remoteAddr, $trustedProxies, true)) {
            return (string) ($request->getClientIp() ?? 'unknown');
        }

        // 优先级：Cloudflare > X-Forwarded-For（首个非可信段）> X-Real-IP > getClientIp
        $candidates = [
            $request->headers->get('CF-Connecting-IP'),
            self::firstForwardedFor($request->headers->get('X-Forwarded-For', '')),
            $request->headers->get('X-Real-IP'),
        ];

        foreach ($candidates as $candidate) {
            if (is_string($candidate) && filter_var(trim($candidate), FILTER_VALIDATE_IP) !== false) {
                return trim($candidate);
            }
        }

        return (string) ($request->getClientIp() ?? 'unknown');
    }

    /**
     * 获取可信代理列表（config/security.php trusted_proxies）
     *
     * 支持逗号分隔字符串或数组两种配置形式。
     *
     * @return array<int, string> 可信代理 IP/CIDR 列表
     */
    public static function getTrustedProxies(): array
    {
        $raw = config('security.trusted_proxies', '');

        if (is_array($raw)) {
            $proxies = $raw;
        } elseif (is_string($raw) && $raw !== '') {
            $proxies = explode(',', $raw);
        } else {
            return [];
        }

        $proxies = array_values(array_filter(array_map(
            static fn($item): string => trim((string) $item),
            $proxies
        ), static fn($item): bool => $item !== ''));

        return $proxies;
    }

    /**
     * 从 X-Forwarded-For 链中取第一个（客户端侧）IP
     *
     * @param string $forwardedFor X-Forwarded-For 头原始值
     * @return string|null 首段 IP（无值返回 null）
     */
    private static function firstForwardedFor(string $forwardedFor): ?string
    {
        if ($forwardedFor === '') {
            return null;
        }

        $parts = explode(',', $forwardedFor);
        $first = trim($parts[0] ?? '');

        return $first !== '' ? $first : null;
    }
}
