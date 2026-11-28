<?php

declare(strict_types=1);

/**
 * 系统部门服务
 *
 * @package App\Services
 * @author  Genie
 * @date    2026-03-12
 */

namespace App\Services;

use App\Models\SysDept;
use App\Models\SysUser;
use App\Dao\SysDeptDao;
use Framework\Basic\BaseService;
use Framework\Tenant\TenantContext;
use Symfony\Component\HttpFoundation\Request;
/**
 * SysDeptService 部门服务
 *
 * 处理部门相关的业务逻辑
  * @extends BaseService<SysDeptDao>
 */
class SysDeptService extends BaseService
{
    /**
     * DAO 实例
     * @var SysDeptDao
     * @return mixed
     */
    protected SysDeptDao $deptDao;

    /**
     * 构造函数
     * @return mixed
     */
    public function __construct()
    {
        parent::__construct();
        $this->deptDao = new SysDeptDao();
        $this->setDao($this->deptDao);
    }

    /**
     * 获取当前请求（每次调用时获取，避免 Workerman 环境下的上下文污染）
     *
     * @return Request|null
     */
    protected function getCurrentRequest(): ?Request
    {
        return app('request');
    }

    /**
     * 获取当前用户
     *
     * @return SysUser|null
     */
    protected function getCurrentUser(): ?SysUser
    {
        $request = $this->getCurrentRequest();
        return $request ? $request->attributes->get('current_user') : null;
    }

    /**
     * 获取当前租户ID
     *
     * @return int|null
     */
    protected function getCurrentTenantId(): ?int
    {
        return TenantContext::getTenantId();
    }

    /**
     * 检查当前用户是否为超级管理员
     *
     * @return bool
     */
    protected function isSuperAdmin(): bool
    {
        $user = $this->getCurrentUser();
        return $user && $user->isSuperAdmin();
    }

    /**
     * 获取所有启用的部门（扁平列表，用于下拉选择）
     *
     * @return array<array-key, mixed>
     */
    public function getAllEnabled(): array
    {
        $query = SysDept::query()
            ->where('status', SysDept::STATUS_ENABLED)
            ->whereNull('delete_time')
            ->orderBy('sort');

        // 如果不是超级管理员，只查询当前租户的部门
        if (!$this->isSuperAdmin()) {
            $tenantId = $this->getCurrentTenantId();
            if ($tenantId) {
                $query->where('tenant_id', $tenantId);
            }
        }

        return $query->get(['id', 'name', 'parent_id', 'code'])->toArray();
    }

    /**
     * 获取部门列表
     *
     * @param array<array-key, mixed> $params 查询参数
     * @return array<array-key, mixed>
     */
    public function getList(array $params): array
    {
        $deptName = $params['name'] ?? ($params['dept_name'] ?? '');
        $deptCode = $params['code'] ?? ($params['dept_code'] ?? '');
        $status = $params['status'] ?? '';

        // 无搜索条件时，直接构建并返回树
        if ($deptName === '' && $deptCode === '' && (string)$status === '') {
            return $this->getDeptTree();
        }

        // 有搜索条件：获取全量数据构建树，再从树中递归过滤
        $query = SysDept::query()
            ->with('leader');

        // 如果不是超级管理员，只查询当前租户的部门
        if (!$this->isSuperAdmin()) {
            $tenantId = $this->getCurrentTenantId();
            if ($tenantId) {
                $query->where('tenant_id', $tenantId);
            }
        }

        $list = $query->orderBy('sort')->get()->toArray();
        $tree = $this->buildTree($list);

        // 从树中递归搜索，保留匹配节点及其祖先链
        $filtered = $this->filterTree($tree, $deptName, $deptCode, $status);

        return $filtered;
    }

    /**
     * 从树中递归过滤，保留匹配节点及其所有子节点
     *
     * @param array<array-key, mixed>  $tree      树形数据
     * @param string $deptName  部门名称关键词
     * @param string $deptCode  部门编码关键词
     * @param string $status    状态
     * @return array<array-key, mixed>
     */
    protected function filterTree(array $tree, string $deptName, string $deptCode, mixed $status): array
    {
        $statusFilter = $this->normalizeStatusFilter($status);
        $result = [];
        foreach ($tree as $item) {
            $nameMatch = ($deptName === '' || stripos((string)($item['name'] ?? ''), $deptName) !== false);
            $codeMatch = ($deptCode === '' || stripos((string)($item['code'] ?? ''), $deptCode) !== false);
            $statusMatch = ($statusFilter === null || (int)($item['status'] ?? 0) === $statusFilter);
            $selfMatched = $nameMatch && $codeMatch && $statusMatch;

            // 当前节点匹配，保留它及其所有子节点
            if ($selfMatched) {
                $result[] = $item;
                continue;
            }

            // 递归检查子节点
            $children = $item['children'] ?? [];
            if (!empty($children)) {
                $filteredChildren = $this->filterTree($children, $deptName, $deptCode, $status);
                if (!empty($filteredChildren)) {
                    $item['children'] = $filteredChildren;
                    $result[] = $item;
                }
            }
        }
        return $result;
    }

    /**
     * 统一前后端状态过滤语义：1=启用，0=禁用（兼容历史字典值 2）
     */
    protected function normalizeStatusFilter(mixed $status): ?int
    {
        if ($status === '' || $status === null) {
            return null;
        }

        $value = (int)$status;
        if ($value === 2) {
            return 0;
        }
        if ($value === 1) {
            return 1;
        }
        if ($value === 0) {
            return 0;
        }

        return null;
    }

    /**
     * 构建树形结构
     *
     * @param array $list   扁平列表
     * @param int   $parentId 父级ID
     * @return array
     */
    /**
     * @return array<array-key, mixed>
     * @param array<array-key, mixed> $list
     */
    protected function buildTree(array $list, int $parentId = 0): array
    {
        // 先按 parent_id 建索引桶，避免 O(n²) 的每层全量扫描
        $buckets = [];
        foreach ($list as $item) {
            $buckets[(int)($item['parent_id'] ?? 0)][] = $item;
        }

        return $this->buildTreeFromBuckets($buckets, $parentId);
    }

    /**
     * 基于索引桶的树构建（O(n)）
     *
     * @param array<int, array<int, array<string, mixed>>> $buckets parent_id => 节点列表
     * @param int $parentId 起始父ID
     * @return array<array-key, mixed>
     */
    protected function buildTreeFromBuckets(array $buckets, int $parentId): array
    {
        $tree = [];
        foreach ($buckets[$parentId] ?? [] as $item) {
            $children = $this->buildTreeFromBuckets($buckets, (int)$item['id']);
            if (!empty($children)) {
                $item['children'] = $children;
            }
            $item['status_text'] = ($item['status'] ?? 0) === SysDept::STATUS_ENABLED ? '启用' : '禁用';
            $tree[] = $item;
        }
        return $tree;
    }

    /**
     * 获取部门树（管理列表用，显示所有状态）
     *
     * @return array
     */
    /**
     * @return array<array-key, mixed>
     */
    public function getDeptTree(): array
    {
        // 如果是超级管理员，查询所有部门（不过滤租户）
        if ($this->isSuperAdmin()) {
            return SysDept::getDeptTree(0, null, false);
        }
        
        // 普通用户只能查询当前租户的部门
        $tenantId = $this->getCurrentTenantId();
        return SysDept::getDeptTree(0, $tenantId, false);
    }


    /**
     * 获取部门选择树（带 label 字段，适配前端 ElTreeSelect）
     *
     * @return array
     */
    /**
     * @return array<array-key, mixed>
     */
    public function getSelectTree(): array
    {
        $query = SysDept::where('status', SysDept::STATUS_ENABLED)
            ->orderBy('sort');

        // 如果不是超级管理员，只查询当前租户的部门
        if (!$this->isSuperAdmin()) {
            $tenantId = $this->getCurrentTenantId();
            if ($tenantId) {
                $query->where('tenant_id', $tenantId);
            }
        }

        $depts = $query->get()->toArray();

        return $this->buildSelectTree($depts, 0);
    }

    /**
     * 构建选择树结构
     *
     * @param array $list     部门列表
     * @param int   $parentId 父ID
     * @return array
     */
            /**
     * @return array<array-key, mixed>
     * @param array<array-key, mixed> $list
             */
    protected function buildSelectTree(array $list, int $parentId = 0): array
    {
        $tree = [];
        foreach ($list as $item) {
            if ((int)($item['parent_id'] ?? 0) === $parentId) {
                $children = $this->buildSelectTree($list, (int)$item['id']);
                $node = [
                    'id' => $item['id'],
                    'value' => $item['id'],
                    'label' => $item['name'],
                    'name' => $item['name'],
                    'code' => $item['code'] ?? '',
                ];
                if (!empty($children)) {
                    $node['children'] = $children;
                }
                $tree[] = $node;
            }
        }
        return $tree;
    }

    /**
     * 获取可访问的部门树（带 label 字段，适配前端 ElTree）
     *
     * @param int $parentId 父部门ID
     * @return array
     */
            /**
     * @return array<array-key, mixed>
             */
    public function getAccessDeptTree(int $parentId = 0): array
    {
        $query = SysDept::where('parent_id', $parentId)
            ->where('status', SysDept::STATUS_ENABLED)
            ->orderBy('sort');

        // 如果不是超级管理员，只查询当前租户的部门
        if (!$this->isSuperAdmin()) {
            $tenantId = $this->getCurrentTenantId();
            if ($tenantId) {
                $query->where('tenant_id', $tenantId);
            }
        }

        $depts = $query->get();

        $tree = [];
        foreach ($depts as $dept) {
            $node = [
                'id'       => $dept->id,
                'value'    => $dept->id,
                'label'    => $dept->name,
                'name'     => $dept->name,
                'code'     => $dept->code,
                'parent_id'=> $dept->parent_id,
                'children' => $this->getAccessDeptTree($dept->id),
            ];
            $tree[] = $node;
        }

        return $tree;
    }

    /**
     * 获取部门详情
     *
     * @param int $deptId 部门ID
     * @return array|null
     */
        /**
     * @return array<array-key, mixed>|null
         */
    public function getDetail(int $deptId): ?array
    {
        $dept = SysDept::find($deptId);

        if (!$dept) {
            return null;
        }

        $data = $this->formatDept($dept);
        $data['path'] = $dept->getPath();

        // 获取子部门数量
        $data['children_count'] = SysDept::where('parent_id', $deptId)->count();

        // 获取部门用户数量
        $data['user_count'] = SysUser::where('dept_id', $deptId)->count();

        return $data;
    }

    /**
     * 创建部门
     *
     * @param array $data     部门数据
     * @param int   $operator 操作人ID
     * @return SysDept|null
     */
        /**
     * @param array<array-key, mixed> $data
         */
    public function create(array $data, int $operator = 0): ?SysDept
    {
        // 检查部门编码是否存在
        if ($this->deptDao->isDeptCodeExists($data['code'])) {
            throw new \Exception('部门编码已存在');
        }

        // 计算 level 字段：祖级列表
        $parentId = (int)($data['parent_id'] ?? 0);
        if ($parentId > 0) {
            // 父部门必须属于当前租户，防止跨租户挂载
            $tenantId = (int)($this->getCurrentTenantId() ?? 0);
            $parentQuery = SysDept::query()->where('id', $parentId);
            if ($tenantId > 0) {
                $parentQuery->where('tenant_id', $tenantId);
            }
            $parentDept = $parentQuery->first();
            if ($parentDept) {
                $data['level'] = $parentDept->level . $parentId . ',';
            } else {
                throw new \Exception('父部门不存在或不属于当前租户');
            }
        } else {
            $data['level'] = '0,';
        }

        // 设置审计字段
        $data['created_by'] = $operator;
        $data['updated_by'] = $operator;

        return SysDept::create($data);
    }

    /**
     * 更新部门
     *
     * @param int   $deptId   部门ID
     * @param array<array-key, mixed> $data     部门数据
     * @param int   $operator 操作人ID
     * @return bool
     */
    public function update(int $deptId, array $data, int $operator = 0): bool
    {
        $dept = SysDept::find($deptId);
        if (!$dept) {
            throw new \Exception('部门不存在');
        }

        // 检查部门编码是否重复
        if (isset($data['code']) && $data['code'] !== $dept->code) {
            if ($this->deptDao->isDeptCodeExists($data['code'], $deptId)) {
                throw new \Exception('部门编码已存在');
            }
        }

        // 检查父部门是否有效
        if (isset($data['parent_id']) && $data['parent_id'] > 0) {
            if ($data['parent_id'] == $deptId) {
                throw new \Exception('父部门不能是自己');
            }

            $parentId = (int)$data['parent_id'];

            // 父部门必须属于当前租户，防止跨租户挂载
            $tenantId = (int)($this->getCurrentTenantId() ?? 0);
            $parentQuery = SysDept::query()->where('id', $parentId);
            if ($tenantId > 0) {
                $parentQuery->where('tenant_id', $tenantId);
            }
            $parentDept = $parentQuery->first();
            if (!$parentDept) {
                throw new \Exception('父部门不存在或不属于当前租户');
            }

            // 防止把后代部门设为父节点造成环：level 存储祖先路径（如 "0,1,2,"）
            if (str_contains((string)$parentDept->level, ',' . $deptId . ',')) {
                throw new \Exception('不能把当前部门的后代设为父部门');
            }
        }

        // 重新计算 level 字段（如果 parent_id 发生变化）
        $parentChanged = false;
        if (isset($data['parent_id'])) {
            $parentId = (int)$data['parent_id'];
            $parentChanged = ($parentId !== (int)$dept->parent_id);
            if ($parentId > 0) {
                $parentDept = SysDept::find($parentId);
                if ($parentDept) {
                    $data['level'] = $parentDept->level . $parentId . ',';
                } else {
                    $data['level'] = '0,';
                }
            } else {
                $data['level'] = '0,';
            }
        }

        // 设置审计字段
        $data['updated_by'] = $operator;

        $dept->fill($data);
        $saved = $dept->save();

        // 换父后同步重算全部子孙的 level，保持树路径一致
        if ($saved && $parentChanged) {
            $this->recalcDescendantLevels($deptId, (string)$dept->level);
        }

        return $saved;
    }

    /**
     * 递归重算指定部门全部子孙的 level 路径
     *
     * @param int $deptId 部门ID
     * @param string $newLevel 该部门重算后的 level 路径（如 "0,1,2,"）
     * @param int $depth 递归深度（防脏数据成环导致死循环）
     * @return void
     */
    protected function recalcDescendantLevels(int $deptId, string $newLevel, int $depth = 0): void
    {
        if ($depth >= 50) {
            return;
        }

        $children = SysDept::query()->where('parent_id', $deptId)->get(['id']);
        foreach ($children as $child) {
            $childLevel = $newLevel . $deptId . ',';
            SysDept::query()->where('id', $child->id)->update(['level' => $childLevel]);
            $this->recalcDescendantLevels((int)$child->id, $childLevel, $depth + 1);
        }
    }

    /**
     * 删除部门
     *
     * @param int $deptId 部门ID
     * @return bool
     */
    public function delete(int|string $deptId): bool
    {
        $dept = SysDept::find($deptId);
        if (!$dept) {
            return false;
        }

        // 检查是否有子部门
        if ($dept->hasChildren()) {
            throw new \Exception('该部门下存在子部门，无法删除');
        }

        // 检查是否有用户
        if ($dept->hasUsers()) {
            throw new \Exception('该部门下存在用户，无法删除');
        }

        // 软删除部门
        return $dept->delete();
    }

    /**
     * 更新部门状态
     *
     * @param int $deptId 部门ID
     * @param int $status 状态
     * @return bool
     */
    public function updateStatus(int $deptId, int $status): bool
    {
        return $this->deptDao->updateStatus($deptId, $status);
    }

    /**
     * 获取所有子部门ID (包含自己)
     *
     * @param int $deptId 部门ID
     * @return array<array-key, mixed>
     */
    public function getAllChildIds(int $deptId): array
    {
        return SysDept::getAllChildIds($deptId);
    }

    // ==================== 辅助方法 ====================

    /**
     * 格式化部门数据
     *
     * @param SysDept|array<string, mixed> $dept 部门
     * @return array<array-key, mixed>
     */
    protected function formatDept(SysDept|array $dept): array
    {
        if ($dept instanceof SysDept) {
            $data = $dept->toArray();
        } else {
            $data = $dept;
        }

        // 格式化时间
        if (isset($data['created_at'])) {
            $data['created_at'] = is_string($data['created_at'])
                ? $data['created_at']
                : $data['created_at']->format('Y-m-d H:i:s');
        }

        if (isset($data['updated_at'])) {
            $data['updated_at'] = is_string($data['updated_at'])
                ? $data['updated_at']
                : $data['updated_at']->format('Y-m-d H:i:s');
        }

        // 状态文本
        $data['status_text'] = $data['status'] === 1 ? '启用' : '禁用';

        return $data;
    }
}