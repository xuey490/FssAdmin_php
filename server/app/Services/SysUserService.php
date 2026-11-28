<?php

declare(strict_types=1);

/**
 * 系统用户服务
 *
 * @package App\Services
 * @author  Genie
 * @date    2026-03-12
 */

namespace App\Services;

use App\Models\SysUser;
use App\Models\SysUserRole;
use App\Models\SysUserMenu;
use App\Models\SysUserPost;
use App\Models\SysUserTenant;
use App\Models\SysRole;
use App\Models\SysMenu;
use App\Models\SysPost;
use App\Dao\SysUserDao;
use App\Services\Casbin\CasbinService;
use Framework\Basic\BaseService;
use Framework\Tenant\TenantContext;

/**
 * SysUserService 用户服务
 *
 * 处理用户相关的业务逻辑
  * @extends BaseService<SysUserDao>
 */
class SysUserService extends BaseService
{
    protected const SYSTEM_PROTECTED_USER_ID = 1;
    /**
     * DAO 实例
     * @var SysUserDao
     * @return mixed
     */
    protected SysUserDao $userDao;

    /**
     * Casbin 服务
     * @var CasbinService
     * @return mixed
     */
    protected CasbinService $casbinService;

    /**
     * 构造函数
     * @return mixed
     */
    public function __construct()
    {
        parent::__construct();
        $this->userDao = new SysUserDao();
        $this->casbinService = new CasbinService();
    }

    // ==================== 用户认证 ====================

    // 注意：原 login() 方法已删除。
    // 该方法未校验目标租户成员资格即按外部传入的 $tenantId 签发 JWT，
    // 属于遗留的公共入口隐患（全项目无调用方，实际登录走 AuthController::login，
    // 其内部使用 SysUserTenant::isUserInTenant 做成员校验）。
    // 如需服务层登录入口，必须复用 AuthController 的完整校验链路，
    // 不要在此重新实现。

    // ==================== 用户管理 ====================

    /**
     * 获取用户列表
     *
     * @param array<array-key, mixed> $params 查询参数
     * @return array<array-key, mixed>
     */
    public function getList(array $params): array
    {
        $page = (int)($params['page'] ?? 1);
        $limit = (int)($params['limit'] ?? 20);
        $keyword = $params['keyword'] ?? '';
        $username = $params['username'] ?? '';
        $phone = $params['phone'] ?? '';
        $status = $params['status'] ?? '';
        $deptId = $params['dept_id'] ?? '';
        $currentUserId = (int)($params['current_user_id'] ?? 0);

        // 获取当前租户ID
        $tenantId = \Framework\Tenant\TenantContext::getTenantId();

        $query = SysUser::query();

        // 不管是超级管理员还是普通管理员，都只能看到自己租户下的用户
        // 这样可以避免超级管理员误将自己的租户ID写入其他租户用户的菜单表
        if ($tenantId) {
            $tenantUserIds = \App\Models\SysUserTenant::where('tenant_id', $tenantId)
                ->pluck('user_id')
                ->toArray();
            
            if (empty($tenantUserIds)) {
                // 如果租户下没有用户，返回空列表
                return [
                    'list' => [],
                    'total' => 0,
                    'page' => $page,
                    'limit' => $limit,
                ];
            }
            
            $query->whereIn('id', $tenantUserIds);
        }

        // keyword 同时模糊匹配 username / realname / phone
        if ($keyword !== '') {
            $query->where(function ($q) use ($keyword) {
                $q->where('username', 'like', "%{$keyword}%")
                  ->orWhere('realname', 'like', "%{$keyword}%")
                  ->orWhere('phone', 'like', "%{$keyword}%");
            });
        }

        if ($username !== '') {
            $query->where('username', 'like', "%{$username}%");
        }

        if ($phone !== '') {
            $query->where('phone', 'like', "%{$phone}%");
        }

        if ($status !== '') {
            $query->where('status', (int)$status);
        }

        // 按部门过滤：从sa_system_user_dept表查询当前租户下该部门的用户
        if ($deptId !== '' && $tenantId) {
            $deptUserIds = \App\Models\SysUserDept::where('dept_id', (int)$deptId)
                ->where('tenant_id', $tenantId)
                ->pluck('user_id')
                ->toArray();
            
            if (empty($deptUserIds)) {
                // 如果该部门在当前租户下没有用户，返回空列表
                return [
                    'list' => [],
                    'total' => 0,
                    'page' => $page,
                    'limit' => $limit,
                ];
            }
            
            $query->whereIn('id', $deptUserIds);
        }

        $total = $query->count();
        // 优化：使用 Eloquent 标准的 skip/take 方法
        $list = $query->orderBy('id', 'desc')
            ->skip(($page - 1) * $limit)
            ->take($limit)
            ->get()
            ->toArray();

        // 格式化数据并加载租户特定的部门信息
        // 批量预取部门映射，替代逐行 2 次查询（N+1）
        $deptMap = [];      // userId => deptId
        $deptsById = [];    // deptId => dept row
        if ($tenantId && $list !== []) {
            $listUserIds = array_column($list, 'id');

            $userDeptRows = \App\Models\SysUserDept::query()
                ->whereIn('user_id', $listUserIds)
                ->where('tenant_id', $tenantId)
                ->get(['user_id', 'dept_id']);
            foreach ($userDeptRows as $row) {
                $deptMap[$row->user_id] = (int) $row->dept_id;
            }

            $deptIds = array_values(array_unique(array_filter($deptMap)));
            if ($deptIds !== []) {
                $deptList = \App\Models\SysDept::query()
                    ->whereIn('id', $deptIds)
                    ->select(['id', 'name', 'code', 'parent_id', 'status'])
                    ->orderBy('id')
                    ->get()
                    ->toArray();
                foreach ($deptList as $dept) {
                    $deptId = (int)($dept['id'] ?? 0);
                    if ($deptId > 0) {
                        $deptsById[$deptId] = $dept;
                    }
                }
            }
        }

        foreach ($list as &$item) {
            $item = $this->formatUser($item);

            // 回填租户特定的部门信息
            if ($tenantId) {
                $tenantDeptId = $deptMap[$item['id']] ?? null;
                if ($tenantDeptId !== null) {
                    $item['dept_id'] = $tenantDeptId;
                    $item['dept'] = $deptsById[$tenantDeptId] ?? null;
                } else {
                    // 用户在当前租户没有部门关联，设置为null
                    $item['dept_id'] = null;
                    $item['dept'] = null;
                }
            }
        }

        return [
            'list' => $list,
            'total' => $total,
            'page' => $page,
            'limit' => $limit,
        ];
    }

    /**
     * 获取用户下拉选择列表（专用于选择组件）
     *
     * @param array<array-key, mixed> $params 查询参数
     * @return array<array-key, mixed>
     */
    public function getSelectorList(array $params): array
    {
        $page = max(1, (int)($params['page'] ?? 1));
        $limit = max(1, (int)($params['limit'] ?? 5));
        $keyword = trim((string)($params['keyword'] ?? ''));
        $status = $params['status'] ?? '';

        $tenantId = TenantContext::getTenantId();
        $query = SysUser::query();

        // 仅返回当前租户用户
        if ($tenantId) {
            $tenantUserIds = SysUserTenant::where('tenant_id', $tenantId)
                ->pluck('user_id')
                ->toArray();

            if (empty($tenantUserIds)) {
                return [
                    'list' => [],
                    'total' => 0,
                    'page' => $page,
                    'limit' => $limit,
                ];
            }

            $query->whereIn('id', $tenantUserIds);
        }

        // 搜索用户名 / 姓名 / 手机号
        if ($keyword !== '') {
            $query->where(function ($q) use ($keyword) {
                $q->where('username', 'like', "%{$keyword}%")
                    ->orWhere('realname', 'like', "%{$keyword}%")
                    ->orWhere('phone', 'like', "%{$keyword}%");
            });
        }

        if ($status !== '') {
            $query->where('status', (int)$status);
        }

        $total = (int)$query->count();

        $list = $query->select(['id', 'username', 'realname', 'phone', 'avatar', 'email', 'status'])
            ->orderBy('id', 'desc')
            ->skip(($page - 1) * $limit)
            ->take($limit)
            ->get()
            ->toArray();

        return [
            'list' => $list,
            'total' => $total,
            'page' => $page,
            'limit' => $limit,
        ];
    }

    /**
     * 获取用户详情
     *
     * @param int $userId 用户 ID
     * @param int $operator 操作人ID（0 表示未知，跳过跨租户防护）
     * @return array<array-key, mixed>|null
     */
    public function getDetail(int $userId, int $operator = 0): ?array

    {
        // 跨租户读防护：普通管理员只能查看本租户用户详情（超管放行）
        $this->assertTargetUserOperable($userId, $operator);

        $user = SysUser::find($userId);

        if (!$user) {
            return null;
        }

        $data = $this->formatUser($user);

        // 获取租户特定的部门ID和部门对象
        $tenantId = \Framework\Tenant\TenantContext::getTenantId();
        if ($tenantId) {
            $tenantDeptId = \App\Models\SysUserDept::getDeptIdByUserAndTenant($userId, $tenantId);
            if ($tenantDeptId !== null) {
                $data['dept_id'] = $tenantDeptId;
                
                // 加载租户特定的部门对象
                $dept = \App\Models\SysDept::find($tenantDeptId);
                if ($dept) {
                    $data['dept'] = $dept->toArray();
                }
            } else {
                // 用户在当前租户没有部门关联，设置为null
                $data['dept_id'] = null;
                $data['dept'] = null;
            }
        }

        // 直接通过中间表获取用户角色（绕过 roles() 的 tenant_id 约束）
        $roleIds = SysUserRole::where('user_id', $userId)->pluck('role_id')->toArray();
        $data['role_ids'] = $roleIds;
        if (!empty($roleIds)) {
            $data['roleList'] = SysRole::whereIn('id', $roleIds)
                ->where('status', SysRole::STATUS_ENABLED)
                ->get()
                ->toArray();
        } else {
            $data['roleList'] = [];
        }

        // 直接通过中间表获取用户岗位（绕过 posts() 关联）
        $postIds = SysUserPost::where('user_id', $userId)->where('status', SysPost::ENABLED_ENABLED)->pluck('post_id')->toArray();
        $data['post_ids'] = $postIds;
        if (!empty($postIds)) {
            $data['postList'] = SysPost::whereIn('id', $postIds)
                ->where('status', SysPost::ENABLED_ENABLED)
                ->get()
                ->toArray();
        } else {
            $data['postList'] = [];
        }

        // 获取用户个人菜单
        $data['menu_ids'] = SysUserMenu::getMenuIdsByUserId($userId, $tenantId);

        return $data;
    }

    /**
     * 创建用户
     *
     * @param array<array-key, mixed> $data     用户数据
     * @param int   $operator 操作人 ID
     * @return SysUser|null
     */
    public function create(array $data, int $operator = 0): ?SysUser
    {
        return $this->transaction(function () use ($data, $operator) {
            // 检查用户名是否存在
             
            if ($this->userDao->isUsernameExists($data['username'])) {
                throw new \Exception('用户名已存在');
            }

            // 检查手机号是否存在
            if (!empty($data['phone']) && $this->userDao->isMobileExists($data['phone'])) {
                throw new \Exception('手机号已存在');
            }

            // 设置审计字段
            $data['created_by'] = $operator;
            $data['updated_by'] = $operator;

            // 密码会自动通过模型 mutator 加密
            if (!isset($data['password'])) {
                // 弱默认密码 '123456' 已移除：改为随机临时密码
                //（正常路径控制器要求必填，此分支仅作内部兜底）
                $data['password'] = bin2hex(random_bytes(6));
            }

            // 创建用户
            $user = SysUser::create($data);
            $tenantId = TenantContext::getTenantId() ?? 0;

            

            // 写入用户-租户关联表
            if ($tenantId > 0) {
                SysUserTenant::addUserToTenant($user->id, $tenantId, false, $operator);
            }
            

            // 分配角色
            if (!empty($data['role_ids'])) {
                SysUserRole::syncUserRolesByTenant($user->id, $tenantId, $data['role_ids'], $operator);
                
                // 将用户和角色相关信息同步到 casbin 表里
                $roles = \App\Models\SysRole::whereIn('id', $data['role_ids'])
                    ->where('status', \App\Models\SysRole::STATUS_ENABLED)
                    ->pluck('code')
                    ->toArray();
                
                foreach ($roles as $roleCode) {
                    $this->casbinService->addRoleForUser($user->id, $roleCode);
                }
            }

            // 分配岗位
            if (!empty($data['post_ids'])) {
                SysUserPost::saveUserPosts($user->id, $data['post_ids'], $tenantId, $operator);
            }

            // 分配个人菜单
            if (!empty($data['menu_ids'])) {
                SysUserMenu::syncUserMenus($user->id, $data['menu_ids'], $tenantId, $operator);
            }

            // 同步用户部门关联
            if (!empty($data['dept_id']) && $tenantId > 0) {
                \App\Models\SysUserDept::syncUserDept($user->id, $tenantId, $data['dept_id'], $operator);
            }

            // Clear menu tree cache if user has role/menu assignments
            SysUser::clearMenuTreeCache($user->id);

            return $user;
        });
    }

    /**
     * 更新用户
     *
     * @param int   $userId   用户 ID
     * @param array<array-key, mixed> $data     用户数据
     * @param int   $operator 操作人 ID
     * @return bool
     */
    public function update(int $userId, array $data, int $operator = 0): bool
    {
        if ($userId === self::SYSTEM_PROTECTED_USER_ID) {
            throw new \Exception('系统内置用户不允许编辑');
        }
        // 跨租户防护：普通管理员只能操作本租户用户（超管放行）
        $this->assertTargetUserOperable($userId, $operator);
        return $this->transaction(function () use ($userId, $data, $operator) {

            //app('cache')->set('update_user_' . $operator, $data);

            $user = SysUser::find($userId);
            if (!$user) {
                throw new \Exception('用户不存在');
            }

            // 检查用户名是否重复
            if (isset($data['username']) && $data['username'] !== $user->username) {
                if ($this->userDao->isUsernameExists($data['username'], $userId)) {
                    throw new \Exception('用户名已存在');
                }
            }

            // 检查手机号是否重复
            if (isset($data['phone']) && $data['phone'] !== $user->phone) {
                if ($this->userDao->isMobileExists($data['phone'], $userId)) {
                    throw new \Exception('手机号已存在');
                }
            }

            // 设置审计字段
            $data['updated_by'] = $operator;

            // 如果修改密码，密码会自动通过模型 mutator 加密
            if (isset($data['password']) && !empty($data['password'])) {
                // 模型自动处理，无需手动加密
            } else {
                unset($data['password']);
            }

            // 更新用户
            $user->fill($data);
            $user->save();

            $tenantId = TenantContext::getTenantId();
            if ($tenantId === null || (int) $tenantId <= 0) {
                // 超管等无租户上下文场景：回退目标用户的默认租户，
                // 禁止以 tenant_id=0 落库（会写坏用户在各租户下的角色/岗位/菜单关联）
                $tenantId = (int) (SysUserTenant::getDefaultTenantId($userId) ?? 0);
            }

            // 更新角色
            if (isset($data['role_ids']) && $tenantId > 0) {
                SysUserRole::syncUserRolesByTenant($userId, $tenantId, $data['role_ids'], $operator);
                // 同步 Casbin
                $this->casbinService->syncUserRolesFromDatabase($userId);
            }

            // 更新岗位
            if (isset($data['post_ids']) && $tenantId > 0) {
                SysUserPost::saveUserPosts($userId, $data['post_ids'], $tenantId);
            }

            // 更新个人菜单
            if (isset($data['menu_ids']) && $tenantId > 0) {
                SysUserMenu::syncUserMenus($userId, $data['menu_ids'], $tenantId, $operator);
            }

            // 同步用户部门关联
            if (isset($data['dept_id']) && $tenantId > 0) {
                \App\Models\SysUserDept::syncUserDept($userId, $tenantId, $data['dept_id'], $operator);
            }

            // Clear menu tree cache if roles or menus changed
            if (isset($data['role_ids']) || isset($data['menu_ids'])) {
                SysUser::clearMenuTreeCache($userId);
            }

            return true;
        });
    }

    /**
     * 删除用户
     *
     * @param int $userId 用户 ID
     * @return bool
     */
    /**
     * 跨租户操作防护：校验操作者可管理目标用户
     *
     * 普通管理员（含租户 admin）只能操作当前租户内的用户；
     * 超级管理员（is_super=1）放行。防止 A 租户 admin 凭角色门禁
     * 重置/删除/禁用 B 租户任意用户。
     *
     * @throws \Exception 当目标用户不属于操作者当前租户且操作者非超管时
     */
    private function assertTargetUserOperable(int $targetUserId, int $operator): void
    {
        if ($operator > 0) {
            /** @var SysUser|null $operatorUser */
            $operatorUser = SysUser::withoutTenancy()->find($operator);
            if ($operatorUser instanceof SysUser && $operatorUser->isSuperAdmin()) {
                return;
            }
        }

        $tenantId = TenantContext::getTenantId();
        if ($tenantId && !SysUserTenant::isUserInTenant($targetUserId, (int) $tenantId)) {
            throw new \Exception('无权操作其他租户的用户');
        }
    }

    public function delete(int $userId, int $operator = 0): bool
    {
        if ($userId === self::SYSTEM_PROTECTED_USER_ID) {
            throw new \Exception('系统内置用户不允许删除');
        }
        // 跨租户防护：普通管理员只能删除本租户用户（超管放行）
        $this->assertTargetUserOperable($userId, $operator);
        $user = SysUser::find($userId);
        if (!$user) {
            return false;
        }

        // 7 处多表写 + Casbin 清理必须原子完成，中途失败回滚避免半删状态
        return $this->transaction(function () use ($user, $userId): bool {
            // 软删除用户
            $user->delete();

            // 删除用户角色关联
            SysUserRole::deleteByUserId($userId);

            // 删除用户岗位关联
            \App\Models\SysUserPost::where('user_id', $userId)->delete();

            // 删除用户菜单关联（所有租户）
            SysUserMenu::deleteByUserId($userId);

            // 删除用户租户关联
            \App\Models\SysUserTenant::where('user_id', $userId)->delete();

            // 删除用户部门关联
            \App\Models\SysUserDept::where('user_id', $userId)->delete();

            // 清除 Casbin 角色
            $this->casbinService->deleteRolesForUser($userId);

            return true;
        });
    }

    /**
     * 更新用户状态
     *
     * @param int $userId 用户 ID
     * @param int $status 状态
     * @return bool
     */
    public function updateStatus(int $userId, int $status, int $operator = 0): bool
    {
        if ($userId === self::SYSTEM_PROTECTED_USER_ID) {
            throw new \Exception('系统内置用户状态不允许修改');
        }
        // 跨租户防护：普通管理员只能操作本租户用户（超管放行）
        $this->assertTargetUserOperable($userId, $operator);
        return $this->userDao->updateStatus($userId, $status);
    }

    /**
     * 重置密码
     *
     * @param int    $userId   用户 ID
     * @param string $password 新密码
     * @return bool
     */
    public function resetPassword(int $userId, string $password = '123456', int $operator = 0): bool
    {
        if ($userId === self::SYSTEM_PROTECTED_USER_ID) {
            throw new \Exception('系统内置用户不允许重置密码');
        }

        // 跨租户防护：普通管理员只能重置本租户用户密码（超管放行），防跨租户账号接管
        $this->assertTargetUserOperable($userId, $operator);

        $user = SysUser::find($userId);
        if (!$user) {
            return false;
        }

        $user->password = $password;
        return $user->save();
    }

    /**
     * 修改密码
     *
     * @param int    $userId      用户 ID
     * @param string $oldPassword 旧密码
     * @param string $newPassword 新密码
     * @return bool
     * @throws \Exception
     */
    public function changePassword(int $userId, string $oldPassword, string $newPassword): bool
    {
        $user = SysUser::find($userId);
        if (!$user) {
            throw new \Exception('用户不存在');
        }

        // 验证旧密码
        if (!$user->verifyPassword($oldPassword)) {
            throw new \Exception('旧密码错误');
        }

        $user->password = $newPassword;
        return $user->save();
    }

    /**
     * 清理用户缓存
     *
     * 清除与用户相关的所有缓存数据
     *
     * @param int $userId 用户 ID
     * @return bool
     */
    /**
     */
    public function clearCache(int $userId): bool
    {
        // 清理用户权限缓存
        $redis = app('redis');
        if ($redis) {
            $redis->del("user:permissions:{$userId}");
            $redis->del("user:menus:{$userId}");
            $redis->del("user:roles:{$userId}");
        }

        return true;
    }

    /**
     * 获取用户已分配的菜单ID列表
     *
     * @param int $userId 用户 ID
     * @return array<array-key, mixed>
     */
    public function getUserMenuIds(int $userId): array
    {
        $tenantId = \Framework\Tenant\TenantContext::getTenantId();
        return SysUserMenu::getMenuIdsByUserId($userId, $tenantId);
    }

    /**
     * 保存用户菜单分配（先清理再写入，并清除用户缓存）
     *
     * @param int   $userId   用户 ID
     * @param array<array-key, mixed> $menuIds  菜单 ID 数组
     * @param int   $operator 操作人 ID
     * @return bool
     */
    public function saveUserMenus(int $userId, array $menuIds, int $operator = 0): bool
    {
        $user = SysUser::find($userId);
        if (!$user) {
            throw new \Exception('用户不存在');
        }

        // 跨租户防护：普通管理员只能给本租户用户分配菜单（超管放行）
        $this->assertTargetUserOperable($userId, $operator);

        // 补全所有父级菜单ID，确保父子联动完整性
        $menuIds = SysMenu::expandWithParentIds($menuIds);

        // 先清理旧记录，再写入新记录
        $tenantId = \Framework\Tenant\TenantContext::getTenantId() ?? 0;
        SysUserMenu::syncUserMenus($userId, $menuIds, $tenantId, $operator);

        // 同步用户菜单权限到 Casbin
        $this->casbinService->syncUserMenuPermissions($userId);

        // Clear menu tree cache (framework cache)
        SysUser::clearMenuTreeCache($userId);

        // 清除用户菜单/权限缓存，使变更立即生效
        $redis = app('redis');
        if ($redis) {
            $redis->del("user:permissions:{$userId}");
            $redis->del("user:menus:{$userId}");
            $redis->del("user:roles:{$userId}");
        }

        return true;
    }

    /**
     * 设置用户首页/工作台
     *
     * @param int    $userId    用户 ID
     * @param string $dashboard 工作台标识
     * @return bool
     * @throws \Exception
     */
    /**
     */
    public function setHomePage(int $userId, string $dashboard, int $operator = 0): bool
    {
        // 跨租户防护：与其他写操作口径一致，防任意改他人工作台
        $this->assertTargetUserOperable($userId, $operator);

        $user = SysUser::find($userId);
        if (!$user) {
            throw new \Exception('用户不存在');
        }

        $user->dashboard = $dashboard;
        return $user->save();
    }

    // ==================== 辅助方法 ====================

    /**
     * 格式化用户数据
     *
     * @param SysUser|array<string, mixed> $user 用户
     * @return array<array-key, mixed>
     */
    protected function formatUser(SysUser|array $user): array
    {
        if ($user instanceof SysUser) {
            $data = $user->toArray();
        } else {
            $data = $user;
        }

        // 移除敏感字段
        unset($data['password']);

        // 格式化时间
        if (isset($data['create_time'])) {
            $data['create_time'] = is_string($data['create_time'])
                ? $data['create_time']
                : $data['create_time']->format('Y-m-d H:i:s');
        }

        if (isset($data['update_time'])) {
            $data['update_time'] = is_string($data['update_time'])
                ? $data['update_time']
                : $data['update_time']->format('Y-m-d H:i:s');
        }

        // 状态文本
        $data['status_text'] = $data['status'] === SysUser::STATUS_ENABLED ? '启用' : '禁用';

        // 数据库值映射到字典值：DB 1=启用 0=禁用 → 字典 1=正常 2=停用
        if (isset($data['status'])) {
         //   $data['status'] = $data['status'] === 0 ? 2 : 1;
        }

        return $data;
    }
}