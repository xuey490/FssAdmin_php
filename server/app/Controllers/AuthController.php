<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Models\SysUser;
use App\Models\SysTenant;
use App\Models\SysUserTenant;
use App\Models\SysUserRole;
use App\Models\SysLoginLog;
use App\Services\SysUserService;
use App\Services\Casbin\CasbinService;
use App\Services\LoginLogService;
use App\Services\IpLocationService;
use Framework\Utils\Captcha;
use Illuminate\Support\Facades\Log;
use Framework\Basic\BaseController;
use Framework\Basic\BaseJsonResponse;
use Framework\Tenant\TenantContext;
use Framework\Tenant\JwtTenantContext;
use Framework\Tenant\SessionTenantContext;
use Framework\Attributes\Route;
use Framework\Attributes\Auth;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\JsonResponse;

class AuthController extends BaseController
{
    /**
     * @return mixed
     */
    protected SysUserService $userService;
    /**
     */
    /**
     * @return mixed
     * @var array<array-key, mixed>
     */
    protected array $jwtConfig;
    /**
     * @return mixed
     */
    protected CasbinService $casbinService;
    /**
     * @return mixed
     */
    protected LoginLogService $loginLogService;
    
    /**
     * IP地理位置服务
     * @var IpLocationService
     * @return mixed
     */
    protected IpLocationService $ipLocationService;

    protected function initialize(): void
    {
        $this->userService     = new SysUserService();
        $this->jwtConfig       = config('jwt', []);
        $this->casbinService   = new CasbinService();
        $this->loginLogService = new LoginLogService();
        $this->ipLocationService = new IpLocationService();
    }

    #[Route(path: '/api/core/login', methods: ['POST'], name: 'auth.login')]
    /** @var \App\Models\SysTenant|null $tenant */
    public function login(Request $request): BaseJsonResponse|JsonResponse
    {
        $username = '';
        try{
            $jsonBody = [];
            $content  = $request->getContent();
            if (!empty($content)) {
                $decoded = json_decode($content, true);
                if (is_array($decoded)) {
                    $jsonBody = $decoded;
                }
            }
            $all = array_merge($request->query->all(), $request->request->all(), $jsonBody);

            $username = $all['username'] ?? '';
            $password = $all['password'] ?? '';
            $code     = $all['code'] ?? '';
            $uuid     = $all['uuid'] ?? '';
            $remember = $all['rememberPassword'] ?? false;
            $tenantId = $all['tenant_id'] ?? null;

            if (empty($username) || empty($password)) {
                $this->recordLoginLog($request, (string) $username, false, '用户名和密码不能为空');
                return $this->fail('用户名和密码不能为空');
            }

            if (empty($tenantId)) {
                $this->recordLoginLog($request, (string) $username, false, '租户ID不能为空');
                return $this->fail('租户ID不能为空');
            }

            if (empty($code) || empty($uuid)) {
                $this->recordLoginLog($request, (string) $username, false, '验证码不能为空');
                return $this->fail('验证码不能为空');
            }

            // 暴力破解防护：按 IP / 账号统计今日登录失败次数，超限临时锁定
            $clientIp    = $request->getClientIp() ?? '0.0.0.0';
            $ipLimit     = (int) config('security.login_max_ip_attempts', 10);
            $userLimit   = (int) config('security.login_max_user_attempts', 5);

            try {
                $ipFails     = $this->loginLogService->countTodayFailedByIp($clientIp);
                $accountFails = $this->loginLogService->countTodayFailedByUsername((string) $username);
            } catch (\Throwable $e) {
                // 计数查询异常不阻断登录（可用性降级），仅记录日志
                Log::error('登录失败计数查询异常: ' . $e->getMessage());
                $ipFails     = 0;
                $accountFails = 0;
            }

            if ($ipLimit > 0 && $ipFails >= $ipLimit) {
                $this->recordLoginLog($request, (string) $username, false, '该IP登录失败次数过多，已被临时锁定');
                return $this->fail('登录失败次数过多，请稍后再试', 429);
            }

            if ($userLimit > 0 && $accountFails >= $userLimit) {
                $this->recordLoginLog($request, (string) $username, false, '该账号登录失败次数过多，已被临时锁定');
                return $this->fail('该账号已临时锁定，请稍后再试', 429);
            }

            // 验证码校验（一次性），双通道兼容：
            // 1) Redis 版（framework\Utils\Captcha，验证通过后即删除，防重放）
            // 2) Session 版（/api/core/captcha 由 SystemController 签发，存 session）
            $captchaPassed = false;
            try {
                $captchaPassed = Captcha::check((string) $code, (string) $uuid);
            } catch (\Throwable $captchaError) {
                // Redis 异常时降级走 session 通道
                $captchaPassed = false;
            }
            if (!$captchaPassed) {
                $captchaPassed = $this->verifySessionCaptcha($request, (string) $code, (string) $uuid);
            }

            if (!$captchaPassed) {
                // 验证码失败只计入 IP 维度（username 传空）：
                // 若计入账号维度，攻击者可用 5 次错误验证码把任意账号锁到次日（账号锁定 DoS）
                $this->recordLoginLog($request, '', false, '验证码错误或已过期(账号: ' . $username . ')');
                return $this->fail('验证码错误或已过期', 400);
            }


            $user = SysUser::where('username', $username)->first();
            if (!$user || !$user->verifyPassword($password)) {
                $this->recordLoginLog($request, $username, false, '用户名或密码错误');
                return $this->fail('用户名或密码错误', 400);
            }

            if ($user->isDisabled()) {
                $this->recordLoginLog($request, $username, false, '账号已被禁用');
                return $this->fail('账号已被禁用', 403);
            }

            $hasTenant = SysUserTenant::isUserInTenant($user->id, (int)$tenantId);
            if (!$hasTenant && !$user->isSuperAdmin()) {
                $this->recordLoginLog($request, $username, false, '您不属于该租户');
                return $this->fail('您不属于该租户', 403);
            }
            /** @var SysTenant|null $tenant */
            $tenant = SysTenant::withoutTenancy()->find($tenantId);
            if (!$tenant || !$tenant->isValid()) {
                $this->recordLoginLog($request, $username, false, '租户无效或已过期');
                return $this->fail('租户无效或已过期', 403);
            }

            // remember 策略：access TTL 恒用配置值（短寿命），
            // remember 仅延长 refresh token 有效期（长会话靠 refresh 换发）
            $accessTtl  = (int) ($this->jwtConfig['ttl'] ?? 3600);
            $refreshTtl = $remember
                ? max(604800, (int) ($this->jwtConfig['refresh_ttl'] ?? 86400))
                : (int) ($this->jwtConfig['refresh_ttl'] ?? 86400);
            $tokenRole = $this->resolveTokenRoleClaim($user, (int) $tenantId);
            $tokens = JwtTenantContext::generateLoginTokens([
                'uid'       => $user->id,
                'name'      => $user->username,
                'nickname'  => $user->realname,
                'tenant_id' => (int)$tenantId,
                'role'      => $tokenRole,
                'roles'     => is_array($tokenRole) ? $tokenRole : [$tokenRole],
            ], $accessTtl, $refreshTtl);


            
            $tenants = SysUserTenant::getTenantsByUser($user->id);
            
            SessionTenantContext::setTenantSession((int)$tenantId, $user->id, $tenants);

            $this->casbinService->syncUserRolesFromDatabase($user->id);

            // 更新登录信息
            $user->updateLoginInfo($this->resolveClientIp($request));

            // 写入日志
            $this->recordLoginLog($request, $user->username, true, '登录成功');

            TenantContext::setTenantIdToRequest($request, (int)$tenantId > 0 ? (int)$tenantId : null);
            TenantContext::setTenantId((int)$tenantId > 0 ? (int)$tenantId : null);

            

            $menus       = $user->getMenuTree();
            $permissions = $user->isSuperAdmin() ? ['*'] : $user->getPermissions();

            $response = $this->success([
                'user' => [
                    'id'       => $user->id,
                    'username' => $user->username,
                    'nickname' => $user->realname,
                    'avatar'   => $user->avatar,
                    'is_admin' => $user->isSuperAdmin(),
                ],
                'access_token'  => $tokens['token'],
                'refresh_token' => $tokens['refresh_token'],
                'expires_in'    => $tokens['ttl'],
                'tenant_id'     => (int)$tenantId,
                'menus'         => $menus,
                'permissions'   => $permissions,
            ], '登录成功');

            $this->setAuthCookies($response, $tokens['token'], $tokens['refresh_token'], $request->isSecure(), $accessTtl, $refreshTtl);

            return $response;
        } catch (\Exception $e) {
            $this->recordLoginLog($request, (string) $username, false, '登录异常：' . $e->getMessage());
            return $this->failFromException($e);
        }             
    }

    #[Route(path: '/api/core/tenants-by-username', methods: ['GET'], name: 'auth.tenantsByUsername')]
    public function getTenantsByUsername(Request $request): BaseJsonResponse
    {
        $username = $request->query->get('username', '');

        if (empty($username)) {
            return $this->fail('用户名不能为空');
        }

        $user = SysUser::where('username', $username)->first();
        if (!$user) {
            return $this->success([]);
        }

        $tenants = SysUserTenant::getTenantsByUser($user->id);

        $validTenants = array_filter($tenants, function ($tenant) {
            /** @var SysTenant|null $tenantModel */
            $tenantModel = SysTenant::withoutTenancy()->find($tenant['id']);
            return $tenantModel && $tenantModel->isValid();
        });

        return $this->success(array_values($validTenants));
    }

    #[Route(path: '/api/core/switch-tenant', methods: ['POST'], name: 'auth.switchTenant')]
    public function switchTenant(Request $request): BaseJsonResponse
    {
        try{
            $jsonBody = [];
            $content  = $request->getContent();
            if (!empty($content)) {
                $decoded = json_decode($content, true);
                if (is_array($decoded)) {
                    $jsonBody = $decoded;
                }
            }
            $all = array_merge($request->query->all(), $request->request->all(), $jsonBody);

            $userId      = $this->getCurrentUserId($request);
            $newTenantId = (int)($all['tenant_id'] ?? 0);

            if (!$userId) {
                return $this->fail('未登录', 401);
            }
            if ($newTenantId <= 0) {
                return $this->fail('租户ID不能为空', 400);
            }

            // 需先加载用户，后续的租户归属/超管判断都依赖它
            $user = SysUser::find($userId);
            if (!$user) {
                return $this->fail('用户不存在', 404);
            }

            // 禁用账号不允许切换租户重新签发双 token
            if ($user->isDisabled()) {
                return $this->fail('账号已被禁用', 403);
            }

            if (!SysUserTenant::isUserInTenant($userId, $newTenantId) && !$user->isSuperAdmin()) {
                return $this->fail('您不属于该租户', 403);
            }

            /** @var SysTenant|null $tenant */
            $tenant = SysTenant::withoutTenancy()->find($newTenantId);
            if (!$tenant || !$tenant->isValid()) {
                return $this->fail('租户无效或已过期', 403);
            }

            SysUserTenant::setDefaultTenant($userId, $newTenantId);

            $tokenRole = $this->resolveTokenRoleClaim($user, $newTenantId);
            $tokens = JwtTenantContext::generateLoginTokens([
                'uid'       => $user->id,
                'name'      => $user->username,
                'nickname'  => $user->realname,
                'tenant_id' => $newTenantId,
                'role'      => $tokenRole,
                'roles'     => is_array($tokenRole) ? $tokenRole : [$tokenRole],
            ]);

            if ($request->hasSession()) {
                SessionTenantContext::switchTenant($newTenantId);
            }

            TenantContext::setTenantId($newTenantId);
            $menus       = $user->getMenuTree();
            $permissions = $user->isSuperAdmin() ? ['*'] : $user->getPermissions();

            $response = $this->success([
                'access_token'  => $tokens['token'],
                'refresh_token' => $tokens['refresh_token'],
                'expires_in'    => $tokens['ttl'],
                'tenant_id'     => $newTenantId,
                'tenant_name'   => $tenant->tenant_name,
                'menus'         => $menus,
                'permissions'   => $permissions,
            ], '切换成功');

            $this->setAuthCookies($response, $tokens['token'], $tokens['refresh_token'], $request->isSecure());

            return $response;
        } catch (\Exception $e) {
            return $this->failFromException($e);
        }     
    }

    #[Route(path: '/api/core/refresh', methods: ['POST'], name: 'auth.refresh')]
    public function refresh(Request $request): BaseJsonResponse
    {
        $refreshToken = $request->cookies->get('refresh_token');

        // 检查 refresh_token 是否存在
        if (!$refreshToken) {
            return $this->fail('Refresh token 不存在，请重新登录', 401);
        }

        try {
            $newRefreshToken = JwtTenantContext::rotateRefreshToken($refreshToken);
            $userId          = JwtTenantContext::validateRefreshToken($newRefreshToken);

            $user = SysUser::find($userId);
            if (!$user) {
                return $this->fail('用户不存在', 404);
            }

            // 禁用账号不允许刷新续期（原实现缺失，禁用账号可无限续命）
            if ($user->isDisabled()) {
                return $this->fail('账号已被禁用', 403);
            }

            $tenantId = SessionTenantContext::getTenantId()
                ?? SysUserTenant::getDefaultTenantId($userId)
                ?? 0;

            $tokenRole = $this->resolveTokenRoleClaim($user, (int) $tenantId);
            $tokens = JwtTenantContext::generateLoginTokens([
                'uid'       => $user->id,
                'name'      => $user->username,
                'nickname'  => $user->realname,
                'tenant_id' => $tenantId,
                'role'      => $tokenRole,
                'roles'     => is_array($tokenRole) ? $tokenRole : [$tokenRole],
            ]); 

            $response = $this->success([
                'access_token'  => $tokens['token'],
                'refresh_token' => $newRefreshToken,
                'expires_in'    => $tokens['ttl'],
            ]);

            $this->setAuthCookies($response, $tokens['token'], $newRefreshToken, $request->isSecure());

            return $response;
        } catch (\Throwable $e) {
            return $this->failFromException($e, 401);
        }
    }

    #[Route(path: '/api/core/logout', methods: ['POST'], name: 'auth.logout')]
    public function logout(Request $request): BaseJsonResponse
    {
        $token        = $request->cookies->get('access_token');
        $refreshToken = $request->cookies->get('refresh_token');

        if ($token) {
            try {
                JwtTenantContext::revokeToken($token);
            } catch (\Throwable $e) {
                // ignore
            }
        }

        // 吊销 refresh token：仅吊销 access token 会让被盗的 refresh token
        // 在登出后仍可无限换新 token
        if ($refreshToken) {
            try {
                app('jwt')->revokeRefreshToken((string) $refreshToken);
            } catch (\Throwable $e) {
                // ignore
            }
        }

        if ($request->hasSession()) {
            SessionTenantContext::clearTenantSession();
        }

        $response = $this->success([], '登出成功');
        $this->clearAuthCookies($response, $request->isSecure());

        return $response;
    }

    #[Route(path: '/api/core/system/user', methods: ['GET'], name: 'auth.me')]
    #[Auth(required: true)]
    public function me(Request $request): BaseJsonResponse
    {
        $userId   = $this->getCurrentUserId($request);
        $tenantId = TenantContext::getTenantId();

        if (!$userId) {
            return $this->fail('登录信息已过期，请重新登录!', 401);
        }

        $user = SysUser::find($userId);
        if (!$user) {
            return $this->fail('用户不存在', 404);
        }

        if (!$tenantId) {
            $tenantId = SysUserTenant::getDefaultTenantId($userId);
        }

        $tenant = $tenantId ? SysTenant::find($tenantId) : null;


        $roles = [];
        if ($tenantId) {
            $roles = SysUserRole::getRoleCodesByTenant($userId, $tenantId);
        }

        $user->load(['posts', 'tenants','roles','menus']);

        
        // 获取当前租户下的部门信息
        $department = null;
        if ($tenantId) {
            $tenantDeptId = \App\Models\SysUserDept::getDeptIdByUserAndTenant($userId, $tenantId);
            if ($tenantDeptId) {
                $dept = \App\Models\SysDept::find($tenantDeptId);
                if ($dept) {
                    $department = [
                        'id'   => $dept->id,
                        'name' => $dept->name,
                    ];
                }
            }
        }

        return $this->success([
            'id'         => $user->id,
            'username'   => $user->username,
            'nickname'   => $user->realname,
            'realname'   => $user->realname,
            'email'      => $user->email,
            'phone'      => $user->phone,
            'avatar'     => $user->avatar,
            'gender'     => $user->gender,
            'signed'     => $user->signed,
            'remark'     => $user->remark,
            'login_time' => $user->login_time,
            'login_ip'   => $user->login_ip,
            'is_admin'   => $user->isSuperAdmin(),
            'buttons'    => $user->isSuperAdmin() ? ['*'] : $user->getPermissions(),
            'roles'      => $roles,
            'department' => $department,
            'posts'      => collect($user->posts)->map(fn($p) => [
                'id'   => $p->id,
                'name' => $p->name,
            ])->values()->all(),
            'tenant'     => $tenant ? [
                'id'   => $tenant->id,
                'name' => $tenant->tenant_name,
                'code' => $tenant->tenant_code,
            ] : null,
        ]);
    }

    #[Route(path: '/api/core/system/menu', methods: ['GET'], name: 'auth.menus')]
    #[Auth(required: true)]
    public function menus(Request $request): BaseJsonResponse
    {
        $userId = $this->getCurrentUserId($request);
        if (!$userId) {
            return $this->fail('未登录', 401);
        }
        $sysUser = SysUser::find($userId);
        if (!$sysUser) {
            return $this->fail('用户不存在', 404);
        }
        return $this->success($sysUser->getMenuTree());
    }

    #[Route(path: '/api/core/user/modifyPassword', methods: ['POST'], name: 'auth.changePassword')]
    #[Auth(required: true)]
    public function changePassword(Request $request): BaseJsonResponse
    {
        $userId = $this->getCurrentUserId($request);
        if (!$userId) {
            return $this->fail('未登录', 401);
        }

        // filter 必须为 false：BaseController::input 默认 htmlspecialchars 转义，
        // 含 & < > " ' 的密码会被改写——旧密码校验必失败、新密码以转义态入库永久锁死账号
        $oldPassword = $this->input('oldPassword', '', false, $request);
        $newPassword = $this->input('newPassword', '', false, $request);

        if (empty($oldPassword) || empty($newPassword)) {
            return $this->fail('旧密码和新密码不能为空');
        }
        if (strlen($newPassword) < 6) {
            return $this->fail('新密码长度不能少于6位');
        }

        try {
            $this->userService->changePassword($userId, $oldPassword, $newPassword);
            return $this->success([], '密码修改成功');
        } catch (\Exception $e) {
            return $this->failFromException($e);
        }
    }

    #[Route(path: '/api/core/user/updateInfo', methods: ['POST'], name: 'auth.updateInfo')]
    #[Auth(required: true)]
    public function updateInfo(Request $request): BaseJsonResponse
    {
        $userId = $this->getCurrentUserId($request);
        if (!$userId) {
            return $this->fail('未登录', 401);
        }

        $body = array_merge(
            $request->request->all(),
            (array) json_decode($request->getContent(), true)
        );

        $data = array_filter([
            'realname' => $body['realname'] ?? null,
            'email'    => $body['email'] ?? null,
            'phone'    => $body['phone'] ?? null,
            'gender'   => $body['gender'] ?? null,
            'signed'   => $body['signed'] ?? null,
            'avatar'   => $body['avatar'] ?? null,
        ], fn($v) => $v !== null);



        try {
            $this->userService->update($userId, $data, $userId);
            $user = SysUser::find($userId);
            return $this->success([
                'id'       => $user->id,
                'username' => $user->username,
                'realname' => $user->realname,
                'nickname' => $user->realname,
                'email'    => $user->email,
                'phone'    => $user->phone,
                'gender'   => $user->gender,
                'signed'   => $user->signed,
                'avatar'   => $user->avatar,
            ], '资料修改成功');
        } catch (\Exception $e) {
            return $this->failFromException($e);
        }
    }

    // ==================== helpers ====================

    /**
     * 校验 Session 版验证码（/api/core/captcha 通道，与 SystemController::verifyCaptcha 同语义）
     *
     * 验证后立即清除 session 中的验证码（一次性），并校验 uuid 绑定防跨会话重放。
     *
     * @param Request $request 当前请求
     * @param string $code 用户输入的验证码
     * @param string $uuid 验证码 uuid
     * @return bool 校验通过返回 true
     */
    protected function verifySessionCaptcha(Request $request, string $code, string $uuid): bool
    {
        if (!$request->hasSession()) {
            return false;
        }

        $session = $request->getSession();
        $sessionCode = $session->get('captcha_code');
        $sessionUuid = $session->get('captcha_uuid');

        // 验证后立即清除（一次性）
        $session->remove('captcha_code');
        $session->remove('captcha_uuid');

        if ($sessionCode === null || $sessionUuid === null) {
            return false;
        }

        // uuid 必须与签发时一致，防止用 A 会话的验证码应答 B 会话的挑战
        if (!is_string($sessionUuid) || !hash_equals($sessionUuid, $uuid)) {
            return false;
        }

        return is_string($sessionCode)
            && strtolower($code) === strtolower($sessionCode);
    }

    protected function getCurrentUserId(Request $request): ?int
    {
        $userId = $request->attributes->get('user')['id'] ?? null;
        if ($userId) {
            return (int)$userId;
        }

        $authHeader = $request->headers->get('Authorization');
        if ($authHeader) {
            $token = JwtTenantContext::extractTokenFromHeader($authHeader);
            if ($token) {
                return JwtTenantContext::getUserIdFromToken($token);
            }
        }

        $token = $request->cookies->get('access_token');
        if ($token) {
            return JwtTenantContext::getUserIdFromToken($token);
        }

        if ($request->hasSession()) {
            return SessionTenantContext::getUserId();
        }

        return null;
    }

    protected function setAuthCookies(
        BaseJsonResponse $response,
        string $accessToken,
        string $refreshToken,
        bool $isSecure,
        ?int $accessTtlOverride = null,
        ?int $refreshTtlOverride = null
    ): void {
        // 统一使用 SameSite=lax：跨站 POST/PUT/DELETE 不会自动携带该 Cookie（具备 CSRF 防护），
        // 同时不影响同站导航与正常使用体验。
        // Cookie TTL 与 token 实际 TTL 对齐（remember 登录经 override 传入实际 refresh TTL）
        $sameSite = 'lax';
        $accessTtl  = $accessTtlOverride ?? (int) ($this->jwtConfig['ttl'] ?? 3600);
        $refreshTtl = $refreshTtlOverride ?? (int) ($this->jwtConfig['refresh_ttl'] ?? 86400);
        $response->headers->setCookie(new Cookie('access_token', $accessToken, time() + $accessTtl, '/', null, $isSecure, true, false, $sameSite));
        $response->headers->setCookie(new Cookie('refresh_token', $refreshToken, time() + $refreshTtl, '/', null, $isSecure, true, false, $sameSite));
    }


    protected function clearAuthCookies(BaseJsonResponse $response, bool $isSecure): void
    {
        $sameSite = 'lax';
        $response->headers->setCookie(new Cookie('access_token', '', time() - 3600, '/', null, $isSecure, true, false, $sameSite));
        $response->headers->setCookie(new Cookie('refresh_token', '', time() - 3600, '/', null, $isSecure, true, false, $sameSite));
    }

    /**
     * 生成写入 token 的角色 claim（按当前租户取角色，空则回退 user）
     *
     * @return array<int, string>|string
     */
    protected function resolveTokenRoleClaim(SysUser $user, int $tenantId): array|string
    {
        if ($user->isSuperAdmin()) {
            return ['super_admin', 'admin'];
        }

        if ($tenantId <= 0) {
            return 'user';
        }

        $roles = SysUserRole::getRoleCodesByTenant((int) $user->id, $tenantId);
        $roles = array_values(array_unique(array_filter($roles, fn($role) => is_string($role) && $role !== '')));

        return $roles !== [] ? $roles : 'user';
    }

    /**
     * 记录登录日志（成功或失败）
     */
    protected function recordLoginLog(Request $request, string $username, bool $success, string $message = ''): void
    {
        try {
            $userAgent = $request->headers->get('User-Agent', '');
            $ip        = $this->resolveClientIp($request);
            
            $location = $this->ipLocationService->getLocation($ip);

            $browser = 'Other';
            foreach (['Edg', 'Edge', 'Chrome', 'Firefox', 'Safari', 'MSIE', 'Trident'] as $b) {
                if (stripos($userAgent, $b) !== false) {
                    if ($b === 'Trident' || $b === 'MSIE') {
                        $browser = 'IE';
                    } elseif ($b === 'Edg') {
                        $browser = 'Edge';
                    } else {
                        $browser = $b;
                    }
                    break;
                }
            }
            $os = 'Other';
            foreach (['Windows', 'Mac', 'Linux', 'Android', 'iPhone', 'iPad', 'iOS'] as $o) {
                if (stripos($userAgent, $o) !== false) {
                    $os = in_array($o, ['iPhone', 'iPad', 'iOS'], true) ? 'iOS' : $o;
                    break;
                }
            }

            $this->loginLogService->record([
                'username'    => $username !== '' ? $username : '未知用户',
                'ip'          => $ip,
                'ip_location' => $location,
                'os'          => $os,
                'browser'     => $browser,
                'status'      => $success ? SysLoginLog::STATUS_SUCCESS : SysLoginLog::STATUS_FAIL,
                'message'     => $message,
            ]);
        } catch (\Throwable $e) {
            // log write failure must not affect main flow
            app('log')->error('AuthController recordLoginLog failed', [
                'username' => $username,
                'success' => $success,
                'message' => $message,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * 统一解析客户端IP，优先代理头并兜底框架识别结果
     */
    protected function resolveClientIp(Request $request): string
    {
        // 统一走 ClientIpResolver：仅配置可信代理后才信任转发头，
        // 杜绝伪造 CF-Connecting-IP/X-Forwarded-For 污染登录日志
        $ip = \Framework\Utils\ClientIpResolver::resolve($request);

        return $ip !== 'unknown' ? $ip : '0.0.0.0';
    }
}