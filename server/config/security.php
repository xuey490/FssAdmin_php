<?php

declare(strict_types=1);

/**
 * 安全策略配置
 *
 * @package Config
 */

return [
    /*
    |--------------------------------------------------------------------------
    | 登录暴力破解防护
    |--------------------------------------------------------------------------
    |
    | 统计今日（自然日）登录失败次数并按阈值临时锁定。
    | 设为 0 表示关闭对应维度的锁定。
    |
    */
    'login_max_ip_attempts' => env('SECURITY_LOGIN_MAX_IP_ATTEMPTS', 10),
    'login_max_user_attempts' => env('SECURITY_LOGIN_MAX_USER_ATTEMPTS', 5),

    /*
    |--------------------------------------------------------------------------
    | 可信代理
    |--------------------------------------------------------------------------
    |
    | 仅在反向代理（Nginx/CDN/Cloudflare）后部署时配置：
    |   env 形式：TRUSTED_PROXIES=10.0.0.1,10.0.0.2
    | 配置后，仅当直连 REMOTE_ADDR 在列表内时才采信
    | CF-Connecting-IP / X-Forwarded-For / X-Real-IP 转发头；
    | 未配置（默认）一律回退 getClientIp()，杜绝伪造头污染审计日志。
    |
    */
    'trusted_proxies' => env('TRUSTED_PROXIES', ''),
];
