<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\SysLoginLog;
use App\Dao\SysLoginLogDao;
use Framework\Basic\BaseService;

/**
 * @extends BaseService<SysLoginLogDao>
 */
class LoginLogService extends BaseService
{
    /**
     * 分页查询登录日志
     * 前端参数：username, ip, status, login_time(数组[start,end]), orderField, orderType, page, pageSize
     * @return array<array-key, mixed>
     * @param array<array-key, mixed> $params
     */
    public function getPageList(array $params): array
    {
        $page     = max(1, (int)($params['page'] ?? 1));
        $pageSize = max(1, (int)($params['limit'] ?? 20));

        $query = SysLoginLog::query();

        if (!empty($params['username'])) {
            $query->where('username', 'like', '%' . $params['username'] . '%');
        }
        if (!empty($params['ip'])) {
            $query->where('ip', 'like', '%' . $params['ip'] . '%');
        }
        // 兼容 status 和 login_status 两种参数名
        $statusVal = $params['status'] ?? $params['login_status'] ?? null;
        if (isset($statusVal) && $statusVal !== '') {
            $query->where('status', (int)$statusVal);
        }
        // 兼容 login_time 数组 和 start_time/end_time 两种传参方式
        if (!empty($params['login_time']) && is_array($params['login_time'])) {
            if (!empty($params['login_time'][0])) {
                $query->where('login_time', '>=', $params['login_time'][0]);
            }
            if (!empty($params['login_time'][1])) {
                $query->where('login_time', '<=', $params['login_time'][1]);
            }
        } else {
            if (!empty($params['start_time'])) {
                $query->where('login_time', '>=', $params['start_time']);
            }
            if (!empty($params['end_time'])) {
                $query->where('login_time', '<=', $params['end_time']);
            }
        }

        $orderField = in_array($params['orderField'] ?? '', ['login_time', 'create_time', 'id'])
            ? $params['orderField'] : 'login_time';
        $orderType  = strtolower($params['orderType'] ?? 'desc') === 'asc' ? 'asc' : 'desc';

        $total = $query->count();
        $list  = $query->orderBy($orderField, $orderType)
            ->offset(($page - 1) * $pageSize)
            ->limit($pageSize)
            ->get()
            ->toArray();

        $size = $pageSize;
        return [
            'data'         => $list,
            'list'         => $list,
            'total'        => $total,
            'page'         => $page,
            'current_page' => $page,
            'size'         => $size,
            'per_page'     => $size,
        ];
    }

    /**
     * 批量删除
     */
    /**
     * @param array<array-key, mixed> $ids
     */
    public function delete(array $ids): int
    {
        return SysLoginLog::whereIn('id', $ids)->delete();
    }

    /**
     * 记录登录日志
     * @param array<array-key, mixed> $data
     */
    public function record(array $data): SysLoginLog
    {
        return SysLoginLog::record($data);
    }

    /**
     * 统计指定IP今日登录失败次数（暴力破解防护）
     *
     * @param string $ip IP地址
     * @return int 失败次数
     */
    public function countTodayFailedByIp(string $ip): int
    {
        $today = date('Y-m-d');

        return SysLoginLog::query()
            ->where('ip', $ip)
            ->where('login_time', '>=', $today . ' 00:00:00')
            ->where('login_time', '<=', $today . ' 23:59:59')
            ->where('status', SysLoginLog::STATUS_FAIL)
            ->count();
    }

    /**
     * 统计指定账号今日登录失败次数（暴力破解防护）
     *
     * @param string $username 用户名
     * @return int 失败次数
     */
    public function countTodayFailedByUsername(string $username): int
    {
        $today = date('Y-m-d');

        return SysLoginLog::query()
            ->where('username', $username)
            ->where('login_time', '>=', $today . ' 00:00:00')
            ->where('login_time', '<=', $today . ' 23:59:59')
            ->where('status', SysLoginLog::STATUS_FAIL)
            ->count();
    }
}