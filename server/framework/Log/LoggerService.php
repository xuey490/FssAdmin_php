<?php

declare(strict_types=1);

/**
 * This file is part of FssPHP Framework.
 *
 * @Filename: LoggerService.php
 * @Developer: Fssphp Team
 * @Email: xuey863toy@gmail.com
 */

namespace Framework\Log;

use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use Stringable;

/**
 * 框架日志服务（PSR-3 兼容）
 *
 * 此前容器注册的 LoggerService::class 类实际缺失，
 * 导致 app('log') 解析失败、Framework 启动日志为 null、
 * 异常报告（Handler::report）与业务日志全部落空。本类补齐该实现：
 * - 按通道分文件写入 storage/logs
 * - 单文件超限滚动（log_size）
 * - 过期日志清理（log_keep_days）
 *
 * @package Framework\Log
 */
class LoggerService implements LoggerInterface
{
    /** @var string 日志通道名（文件名前缀） */
    protected string $channel;

    /** @var string 日志目录 */
    protected string $logPath;

    /** @var int 单文件最大字节，超过后滚动为 .1 文件 */
    protected int $logSize;

    /** @var int 日志保留天数 */
    protected int $keepDays;

    /** @var string 时间戳格式 */
    protected string $dateFormat;

    /**
     * @param array<string, mixed> $config config/log.php 配置
     */
    public function __construct(array $config = [])
    {
        $this->channel     = (string) ($config['log_channel'] ?? 'app');
        $this->logPath     = (string) ($config['log_path'] ?? (BASE_PATH . '/storage/logs'));
        $this->logSize     = (int) ($config['log_size'] ?? 5242880);
        $this->keepDays    = (int) ($config['log_keep_days'] ?? 30);
        $this->dateFormat  = (string) ($config['log_date_format'] ?? 'Y-m-d H:i:s');

        if (!is_dir($this->logPath)) {
            @mkdir($this->logPath, 0755, true);
        }
    }

    /**
     * 记录任意级别日志
     *
     * @param mixed $level PSR-3 级别
     * @param string|Stringable $message 消息
     * @param array<string, mixed> $context 上下文
     */
    public function log($level, $message, array $context = []): void
    {
        $this->write((string) $level, $message, $context);
    }

    /**
     * 记录 emergency 级别日志
     *
     * @param string|Stringable $message 消息
     * @param array<string, mixed> $context 上下文
     */
    public function emergency($message, array $context = []): void
    {
        $this->write(LogLevel::EMERGENCY, $message, $context);
    }

    /**
     * 记录 alert 级别日志
     *
     * @param string|Stringable $message 消息
     * @param array<string, mixed> $context 上下文
     */
    public function alert($message, array $context = []): void
    {
        $this->write(LogLevel::ALERT, $message, $context);
    }

    /**
     * 记录 critical 级别日志
     *
     * @param string|Stringable $message 消息
     * @param array<string, mixed> $context 上下文
     */
    public function critical($message, array $context = []): void
    {
        $this->write(LogLevel::CRITICAL, $message, $context);
    }

    /**
     * 记录 error 级别日志
     *
     * @param string|Stringable $message 消息
     * @param array<string, mixed> $context 上下文
     */
    public function error($message, array $context = []): void
    {
        $this->write(LogLevel::ERROR, $message, $context);
    }

    /**
     * 记录 warning 级别日志
     *
     * @param string|Stringable $message 消息
     * @param array<string, mixed> $context 上下文
     */
    public function warning($message, array $context = []): void
    {
        $this->write(LogLevel::WARNING, $message, $context);
    }

    /**
     * 记录 notice 级别日志
     *
     * @param string|Stringable $message 消息
     * @param array<string, mixed> $context 上下文
     */
    public function notice($message, array $context = []): void
    {
        $this->write(LogLevel::NOTICE, $message, $context);
    }

    /**
     * 记录 info 级别日志
     *
     * @param string|Stringable $message 消息
     * @param array<string, mixed> $context 上下文
     */
    public function info($message, array $context = []): void
    {
        $this->write(LogLevel::INFO, $message, $context);
    }

    /**
     * 记录 debug 级别日志
     *
     * @param string|Stringable $message 消息
     * @param array<string, mixed> $context 上下文
     */
    public function debug($message, array $context = []): void
    {
        $this->write(LogLevel::DEBUG, $message, $context);
    }

    /**
     * 写入日志（含大小滚动与过期清理）
     *
     * @param string $level 级别
     * @param mixed $message 消息
     * @param array<string, mixed> $context 上下文
     * @return void
     */
    protected function write(string $level, $message, array $context): void
    {
        try {
            $file = $this->logPath . DIRECTORY_SEPARATOR . $this->channel . '.log';

            $this->rotate($file);
            $this->cleanup();

            $line = sprintf(
                "[%s] [%s] %s %s\n",
                date($this->dateFormat),
                strtoupper($level),
                (string) $message,
                $context !== [] ? json_encode($context, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) : ''
            );

            file_put_contents($file, $line, FILE_APPEND | LOCK_EX);
        } catch (\Throwable $e) {
            // 日志通道故障不允许影响主流程
            error_log('[LoggerService] write failed: ' . $e->getMessage());
        }
    }

    /**
     * 单文件超限滚动：当前文件重命名为 .1（覆盖旧滚动文件）
     *
     * @param string $file 当前日志文件路径
     * @return void
     */
    protected function rotate(string $file): void
    {
        if (!is_file($file) || filesize($file) < $this->logSize) {
            return;
        }

        $rotated = $file . '.1';
        if (is_file($rotated)) {
            @unlink($rotated);
        }
        @rename($file, $rotated);
    }

    /**
     * 清理超过保留天数的日志文件
     *
     * @return void
     */
    protected function cleanup(): void
    {
        if ($this->keepDays <= 0 || !is_dir($this->logPath)) {
            return;
        }

        // 每次写入都全量扫描开销大，按 1% 概率触发即可
        if (random_int(1, 100) !== 1) {
            return;
        }

        $cutoff = time() - $this->keepDays * 86400;
        $files = glob($this->logPath . DIRECTORY_SEPARATOR . '*.log*') ?: [];
        foreach ($files as $file) {
            $mtime = @filemtime($file);
            if ($mtime !== false && $mtime < $cutoff) {
                @unlink($file);
            }
        }
    }
}
