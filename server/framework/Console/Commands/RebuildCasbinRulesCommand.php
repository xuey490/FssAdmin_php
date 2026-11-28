<?php

declare(strict_types=1);

/**
 * Casbin 规则重建命令
 *
 * 从真源（SysRoleMenu / SysUserRole）重建 casbin_rule 中的租户作用域策略：
 * - p 行：subject = 't{tenantId}:{roleCode}'，由角色的菜单/按钮 slug 生成
 * - g 行：v1 = 't{tenantId}:{roleCode}'，由 SysUserRole（user_id, role_id, tenant_id）生成
 *
 * 背景：角色编码可能跨租户重复（如多租户都有 'admin'），裸编码在 casbin_rule
 * 中会造成同编码跨租户策略/绑定并集（越权面）。改造后的写入路径已统一使用
 * 租户作用域键，本命令用于一次性迁移存量数据（幂等：按已知角色编码清理后重建）。
 *
 * 使用方法：
 *   php novaphp casbin:rebuild            # 执行重建（默认 dry-run 预览统计）
 *   php novaphp casbin:rebuild --apply    # 实际写入
 *
 * @package Framework\Console\Commands
 */

namespace Framework\Console\Commands;

use App\Models\SysMenu;
use App\Models\SysRole;
use App\Models\SysRoleMenu;
use App\Models\SysUserRole;
use App\Services\Casbin\CasbinService;
use App\Services\Casbin\DatabaseAdapter;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

class RebuildCasbinRulesCommand extends Command
{
    /**
     * 命令名称
     *
     * @var string
     */
    protected static $defaultName = 'casbin:rebuild';

    /**
     * 配置命令
     *
     * @return void
     */
    protected function configure(): void
    {
        $this->setName(self::$defaultName)
             ->setDescription('从真源重建 casbin_rule 租户作用域策略')
             ->setHelp('将 p/g 规则重建为 t{tenantId}:{roleCode} 作用域格式，幂等可重复执行。')
             ->addOption('apply', null, InputOption::VALUE_NONE, '实际执行写入（缺省仅预览统计）');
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

        try {
            /** @var CasbinService $casbin */
            $casbin = app(CasbinService::class);
            $adapter = $casbin->getEnforcer()->getAdapter();
            if (!$adapter instanceof DatabaseAdapter) {
                $io->error('DatabaseAdapter 不可用，无法重建规则');
                return Command::FAILURE;
            }

            // ===== 1. 重建 p 策略（subject = 租户作用域角色键） =====
            /** @var \Illuminate\Database\Eloquent\Collection<int, SysRole> $roles */
            $roles = SysRole::query()->get(['id', 'code', 'tenant_id']);

            $newPolicies = [];
            foreach ($roles as $role) {
                $tenantId = (int) ($role->tenant_id ?? 0);
                $roleKey = CasbinService::casbinRoleKey($tenantId, (string) $role->code);

                $menuIds = SysRoleMenu::query()
                    ->where('role_id', $role->id)
                    ->where('tenant_id', $tenantId)
                    ->pluck('menu_id')
                    ->all();

                if ($menuIds === []) {
                    continue;
                }

                /** @var \Illuminate\Database\Eloquent\Collection<int, SysMenu> $menus */
                $menus = SysMenu::query()
                    ->whereIn('id', $menuIds)
                    ->where('status', SysMenu::STATUS_ENABLED)
                    ->whereNotNull('slug')
                    ->where('slug', '!=', '')
                    ->get()
                    ->all();

                foreach ($menus as $menu) {
                    foreach ($this->buildPolicies($roleKey, $menu) as $policy) {
                        $newPolicies[] = $policy;
                    }
                }
            }

            // ===== 2. 重建 g 绑定（v1 = 租户作用域角色键） =====
            $roleTable = (new SysRole)->getTable();
            /** @var \Illuminate\Database\Eloquent\Collection<int, SysUserRole> $userRoleRows */
            $userRoleRows = SysUserRole::query()
                ->join($roleTable, 'role_id', '=', $roleTable . '.id')
                ->where($roleTable . '.status', SysRole::STATUS_ENABLED)
                ->get(['user_id', 'tenant_id', $roleTable . '.code']);

            $newGroupings = [];
            foreach ($userRoleRows as $row) {
                $roleKey = CasbinService::casbinRoleKey((int) ($row->tenant_id ?? 0), (string) $row->getAttribute('code'));
                $newGroupings[] = [(string) $row->user_id, $roleKey];
            }

            $io->section('重建统计（预览）');
            $io->table(['类别', '行数'], [
                ['p 策略（新）', count($newPolicies)],
                ['g 绑定（新）', count($newGroupings)],
            ]);

            if (!$apply) {
                $io->note('dry-run 预览完成。加 --apply 实际写入。');
                return Command::SUCCESS;
            }

            // ===== 3. 清理旧规则（幂等：裸编码旧行 + 已作用域化旧行） =====
            foreach ($roles as $role) {
                $code = (string) $role->code;
                $roleKey = CasbinService::casbinRoleKey((int) ($role->tenant_id ?? 0), $code);

                // 裸编码旧行：p 的 v0 / g 的 v1
                $adapter->removeFilteredPolicy('p', 'p', 0, $code);
                $adapter->removeFilteredPolicy('g', 'g', 1, $code);
                // 已作用域化旧行（重复执行清理）
                $adapter->removeFilteredPolicy('p', 'p', 0, $roleKey);
                $adapter->removeFilteredPolicy('g', 'g', 1, $roleKey);
            }

            // ===== 4. 写入新规则 =====
            if ($newPolicies !== []) {
                $adapter->addPolicies('p', 'p', $newPolicies);
            }
            foreach ($newGroupings as $grouping) {
                $adapter->addPolicy('g', 'g', $grouping);
            }

            // ===== 5. 单次全量加载同步内存 =====
            $casbin->getEnforcer()->loadPolicy();
            $casbin->clearAllCache();

            $io->success(sprintf('重建完成：p=%d 条，g=%d 条（内存已同步，缓存已清空）', count($newPolicies), count($newGroupings)));
            return Command::SUCCESS;
        } catch (\Throwable $e) {
            $io->error('重建失败: ' . $e->getMessage());
            return Command::FAILURE;
        }
    }

    /**
     * 构建角色菜单的 p 策略（与 CasbinService::buildPoliciesFromMenu 同逻辑）
     *
     * CasbinService 的方法为 protected，命令侧以同逻辑内联实现，保持行为一致。
     *
     * @param string $roleKey 租户作用域角色键
     * @param SysMenu $menu 菜单
     * @return array<int, array<int, string>> 策略列表
     */
    private function buildPolicies(string $roleKey, SysMenu $menu): array
    {
        $policies = [];
        $permission = (string) ($menu->slug ?? '');
        $path = (string) ($menu->path ?? '');

        if ($permission !== '') {
            $parts = explode(':', $permission);
            if (count($parts) >= 3) {
                $module = $parts[0];
                $controller = $parts[1];
                $action = $parts[2];

                $httpMethod = $this->getHttpMethod($action);
                $apiPath = "/api/{$module}/{$controller}";

                $policies[] = [$roleKey, $apiPath, $httpMethod];

                if (in_array($action, ['list', 'query'], true)) {
                    $policies[] = [$roleKey, $apiPath . '/list', 'GET'];
                    $policies[] = [$roleKey, $apiPath . '/*', 'GET'];
                }
            }
        }

        if ($path !== '' && str_starts_with($path, '/')) {
            $policies[] = [$roleKey, $path, '*'];

            if ($menu->isMenu()) {
                $policies[] = [$roleKey, $path . '/*', '*'];
            }
        }

        return $policies;
    }

    /**
     * 动作 → HTTP 方法映射（与 CasbinService::getHttpMethod 同逻辑）
     *
     * @param string $action 动作
     * @return string HTTP 方法
     */
    private function getHttpMethod(string $action): string
    {
        return match ($action) {
            'list', 'index', 'query', 'read', 'detail', 'tree' => 'GET',
            'save', 'create', 'add' => 'POST',
            'update', 'edit', 'status', 'password', 'cache', 'home', 'menu' => 'PUT',
            'destroy', 'delete', 'remove' => 'DELETE',
            default => '*',
        };
    }
}
