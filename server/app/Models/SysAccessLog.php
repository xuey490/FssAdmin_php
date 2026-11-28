<?php

declare(strict_types=1);

namespace App\Models;

use Framework\Basic\BaseLaORMModel;

/**
 * SysAccessLog - 访问日志模型。
 *
 * @package App\Models
 *
 * @property int         $id           主键
 * @property int         $user_id      用户ID
 * @property string      $user_name    用户名
 * @property string      $ip           客户端IP
 * @property string      $method       请求方法
 * @property string      $path         请求路径
 * @property string|null $query_string 查询字符串
 * @property int         $status_code  状态码
 * @property int         $duration_ms  耗时(毫秒)
 * @property string|null $user_agent   客户端标识
 * @property string|null $referer      来源
 * @property string|null $request_body 请求体
 * @property string      $created_at   创建时间
 * @property int         $tenant_id    所属租户ID
 */
class SysAccessLog extends BaseLaORMModel
{
    /**
     * @return mixed
     */
    protected $table = 'sa_system_access_log';

    /**
     * @return mixed
     */
    public $timestamps = false;

    /**
     * @return mixed
     */
    protected $fillable = [
        'user_id',
        'user_name',
        'ip',
        'method',
        'path',
        'query_string',
        'status_code',
        'duration_ms',
        'user_agent',
        'referer',
        'request_body',
        'created_at',
        'tenant_id',
    ];
}
