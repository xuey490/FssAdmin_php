<?php

declare(strict_types=1);

/**
 * AiProvider.api_key 存量明文加密迁移命令
 *
 * 将 sa_ai_provider 表中未加密（无 "enc:v1:" 前缀）的 api_key 逐行加密回写。
 * 幂等：已加密行自动跳过，可重复执行。
 *
 * 使用方法：
 *   php novaphp ai:encrypt-keys            # 预览待加密行数
 *   php novaphp ai:encrypt-keys --apply    # 实际加密回写
 *
 * 注意：运行前确保 AI_ENVELOPE_KEY（或 jwt.secret）已配置且此后不再变更，
 * 更换密钥会使既有密文不可解。
 *
 * @package Framework\Console\Commands
 */

namespace Framework\Console\Commands;

use App\Common\EnvelopeCrypto;
use App\Models\AiProvider;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

class EncryptAiProviderKeysCommand extends Command
{
    /**
     * 命令名称
     *
     * @var string
     */
    protected static $defaultName = 'ai:encrypt-keys';

    /**
     * 配置命令
     *
     * @return void
     */
    protected function configure(): void
    {
        $this->setName(self::$defaultName)
             ->setDescription('将 AiProvider 存量明文 api_key 加密落库（幂等）')
             ->setHelp('扫描 sa_ai_provider 表，对未加密的 api_key 逐行加密回写。')
             ->addOption('apply', null, InputOption::VALUE_NONE, '实际执行加密回写（缺省仅预览）');
    }

    /**
     * 执行命令
     *
     * @param InputInterface $input 输入
     * @param OutputInterface $output 输出
     * @return int 退出码
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $apply = (bool) $input->getOption('apply');

        // 绕过模型访问器直接读库，判定原始存储值是否已加密
        // 静态调用 trait 方法（PHPStan 可见），绕过租户作用域取完整行
        $rows = AiProvider::withoutTenancy()->get(['id', 'api_key']);
        $pending = [];
        foreach ($rows as $row) {
            $stored = (string) $row->getAttribute('api_key');
            if ($stored !== '' && !EnvelopeCrypto::isEncrypted($stored)) {
                $pending[(int) $row->id] = $stored;
            }
        }

        $io->section('迁移统计（预览）');
        $io->table(['类别', '数量'], [
            ['总记录数', count($rows)],
            ['待加密行', count($pending)],
            ['已加密行', count($rows) - count($pending)],
        ]);

        if (!$apply) {
            $io->note('dry-run 预览完成。加 --apply 实际加密回写。');
            return Command::SUCCESS;
        }

        if ($pending === []) {
            $io->success('无待加密行。');
            return Command::SUCCESS;
        }

        $encrypted = 0;
        $failed = 0;
        foreach ($pending as $id => $plaintext) {
            try {
                AiProvider::withoutTenancy()
                    ->where('id', $id)
                    ->update(['api_key' => EnvelopeCrypto::encrypt($plaintext)]);
                $encrypted++;
            } catch (\Throwable $e) {
                $failed++;
                error_log(sprintf('[ai:encrypt-keys] 行 %d 加密失败: %s', $id, $e->getMessage()));
            }
        }

        if ($failed > 0) {
            $io->warning(sprintf("完成但有失败：加密 %d 行，失败 %d 行（详见错误日志）", $encrypted, $failed));
            return Command::FAILURE;
        }

        $io->success(sprintf('迁移完成：已加密 %d 行。', $encrypted));
        return Command::SUCCESS;
    }
}
