<?php

declare(strict_types=1);

/**
 * 信封加密工具（AES-256-GCM）
 *
 * 用于 AiProvider.api_key 等敏感凭据的落库加密：
 * - 密钥：env('AI_ENVELOPE_KEY')（Base64 或裸字符串），未配置时从
 *   config('jwt.secret') 做 sha256 派生（派生逻辑见 deriveKey()）。
 * - 密文格式："enc:v1:" 前缀 + base64(iv 12B) + ":" + base64(ciphertext) + ":" + base64(tag 16B)
 * - 解密按前缀判定，未加密的存量明文原样返回（迁移期兼容）。
 *
 * @package App\Common
 */

namespace App\Common;

final class EnvelopeCrypto
{
    /**
     * 加密版本前缀
     */
    private const PREFIX = 'enc:v1:';

    /**
     * 加密明文
     *
     * @param string $plaintext 原文
     * @return string "enc:v1:..." 密文
     * @throws \RuntimeException openssl 不可用或加密失败时抛出
     */
    public static function encrypt(string $plaintext): string
    {
        if ($plaintext === '') {
            return '';
        }

        $key = self::deriveKey();
        $iv = random_bytes(12);
        $tag = '';

        $ciphertext = openssl_encrypt($plaintext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
        if ($ciphertext === false) {
            throw new \RuntimeException('加密失败');
        }

        return self::PREFIX
            . base64_encode($iv) . ':'
            . base64_encode($ciphertext) . ':'
            . base64_encode($tag);
    }

    /**
     * 解密密文
     *
     * @param string|null $payload 密文（或未加密的存量明文）
     * @return string 明文（空值返回空串；非 enc:v1: 前缀原样返回）
     */
    public static function decrypt(?string $payload): string
    {
        if ($payload === null || $payload === '') {
            return '';
        }

        // 未加密的存量明文：原样返回（迁移期兼容，迁移命令负责加密回写）
        if (!str_starts_with($payload, self::PREFIX)) {
            return $payload;
        }

        $body = substr($payload, strlen(self::PREFIX));
        $parts = explode(':', $body);
        if (count($parts) !== 3) {
            throw new \RuntimeException('密文格式非法');
        }

        $iv = base64_decode($parts[0], true);
        $ciphertext = base64_decode($parts[1], true);
        $tag = base64_decode($parts[2], true);
        if ($iv === false || $ciphertext === false || $tag === false) {
            throw new \RuntimeException('密文解码失败');
        }

        $key = self::deriveKey();
        $plaintext = openssl_decrypt($ciphertext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
        if ($plaintext === false) {
            throw new \RuntimeException('解密失败（密钥不匹配或数据被篡改）');
        }

        return $plaintext;
    }

    /**
     * 判断是否为已加密的密文
     *
     * @param string|null $payload 待判断值
     * @return bool 是密文返回 true
     */
    public static function isEncrypted(?string $payload): bool
    {
        return $payload !== null && str_starts_with($payload, self::PREFIX);
    }

    /**
     * 派生 32 字节密钥
     *
     * 优先使用 env('AI_ENVELOPE_KEY')（建议 openssl rand -base64 32 生成）；
     * 未配置时从 JWT 密钥 sha256 派生——JWT 密钥本身已受 env 保护，
     * 派生保证得到 32 字节对称密钥。更换 AI_ENVELOPE_KEY 会使旧密文不可解，
     * 必须先解密存量再轮换。
     *
     * @return string 32 字节密钥
     */
    private static function deriveKey(): string
    {
        $envKey = '';
        if (function_exists('env')) {
            $envKey = (string) (env('AI_ENVELOPE_KEY') ?? '');
        }

        if ($envKey !== '') {
            $decoded = base64_decode($envKey, true);
            // Base64 解码成功且长度合适时直接使用，否则按原始字符串取哈希
            $keyMaterial = ($decoded !== false && strlen($decoded) >= 32) ? $decoded : $envKey;
        } else {
            $jwtSecret = '';
            if (function_exists('config')) {
                try {
                    $jwtSecret = (string) (config('jwt.secret') ?? '');
                } catch (\Throwable $e) {
                    // 容器未就绪（裸 CLI）时降级到 env 直读
                    $jwtSecret = '';
                }
            }
            if ($jwtSecret === '' && function_exists('env')) {
                $jwtSecret = (string) (env('JWT_SECRET') ?? '');
            }
            $keyMaterial = $jwtSecret !== '' ? $jwtSecret : 'fssphp-envelope-fallback';
        }

        return hash('sha256', $keyMaterial, true);
    }
}
