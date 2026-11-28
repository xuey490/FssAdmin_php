<?php

declare(strict_types=1);

namespace App\Services;

use Framework\Basic\BaseDao;
use Framework\Basic\BaseService;
use Framework\Tenant\TenantContext;

/**
 * @extends BaseService<BaseDao>
 */
class DatabaseMaintainService extends BaseService
{
    protected function db(): mixed
    {
        return app('db');
    }

    protected function getDatabase(): string
    {
        return config('database.database', '');
    }

    /**
     * 获取所有数据表（无分页，支持名称搜索）
     * @return array<array-key, mixed>
     * @param array<array-key, mixed> $params
     */
    public function getTables(array $params = []): array
    {
        $name = $params['name'] ?? '';

        $rows = $this->db()->select("SHOW TABLE STATUS");

        $list = [];
        foreach ($rows as $row) {
            $row = (array)$row;
            $tableName = $row['Name'] ?? '';

            if ($name !== '' && stripos($tableName, $name) === false) {
                continue;
            }

            $dataFree   = (int)($row['Data_free'] ?? 0);
            $dataLength = (int)($row['Data_length'] ?? 0) + (int)($row['Index_length'] ?? 0);

            $list[] = [
                'name'        => $tableName,
                'comment'     => $row['Comment'] ?? '',
                'engine'      => $row['Engine'] ?? '',
                'rows'        => (int)($row['Rows'] ?? 0),
                'data_free'   => $this->formatBytes($dataFree),
                'data_length' => $this->formatBytes($dataLength),
                'collation'   => $row['Collation'] ?? '',
                'create_time' => $row['Create_time'] ?? '',
                'update_time' => $row['Update_time'] ?? '',
            ];
        }

        return $list;
    }

    /**
     * 获取数据源（所有表名+注释）
     *
     * @return array<array-key, mixed>
     */
    public function getDataSource(): array
    {
        // 之前误返回了表名数组，应该返回数据源连接名称列表
        $connections = config('database.connections', []);
        $keys = array_keys($connections);
        return empty($keys) ? ['mysql'] : $keys;
    }

    /**
     * 获取表字段详情（含注释）
     *
     * @return array<array-key, mixed>
     */
    public function getTableDetailed(string $tableName): array
    {
        if (empty($tableName)) return [];

        // 表名安全校验：格式白名单 + 存在性校验，杜绝 SQL 注入与越权
        $safeTable = $this->assertValidTableName($tableName);
        $this->assertTableExists($safeTable);

        // 优先用 SHOW FULL COLUMNS，兼容性最好且一定能拿到注释
        $rows = $this->db()->select("SHOW FULL COLUMNS FROM `{$safeTable}`");

        return array_map(fn($r) => [
            'column_name'    => ((array)$r)['Field'] ?? '',
            'column_type'    => ((array)$r)['Type'] ?? '',
            'column_key'     => ((array)$r)['Key'] ?? '',
            'is_nullable'    => (((array)$r)['Null'] ?? '') === 'YES',
            'column_default' => ((array)$r)['Default'] ?? null,
            'column_comment' => ((array)$r)['Comment'] ?? '',
        ], $rows);
    }

    /**
     * 获取建表语句
     *
     * @return array<array-key, mixed>
     */
    public function getCreateTableSql(string $tableName): array
    {
        if (empty($tableName)) return ['sql' => ''];

        // 表名安全校验：格式白名单 + 存在性校验
        $safeTable = $this->assertValidTableName($tableName);
        $this->assertTableExists($safeTable);

        $rows = $this->db()->select("SHOW CREATE TABLE `{$safeTable}`");
        if (empty($rows)) return ['sql' => ''];

        $row = (array)$rows[0];
        // 键名可能是 'Create Table' 或 'Create View'
        $sql = $row['Create Table'] ?? $row['Create View'] ?? '';

        return ['table' => $safeTable, 'sql' => $sql];
    }

    /**
     * 获取回收站数据（delete_time 不为空的记录）
     *
     * @param array<array-key, mixed> $params
     * @return array<array-key, mixed>
     */
    public function getRecycleData(array $params = []): array
    {
        $table = $params['table'] ?? '';
        $page  = max(1, (int)($params['page'] ?? 1));
        $limit = min(200, max(1, (int)($params['limit'] ?? 20)));

        if (empty($table)) {
            return ['list' => [], 'total' => 0, 'page' => $page, 'limit' => $limit];
        }

        // 表名安全校验：格式白名单 + 存在性校验
        $safeTable = $this->assertValidTableName((string)$table);
        $this->assertTableExists($safeTable);

        // 检查是否有 delete_time 字段
        $cols = $this->db()->select("DESCRIBE `{$safeTable}`");
        $hasDeleteTime = false;
        foreach ($cols as $col) {
            if (((array)$col)['Field'] === 'delete_time') {
                $hasDeleteTime = true;
                break;
            }
        }

        if (!$hasDeleteTime) {
            return ['list' => [], 'total' => 0, 'page' => $page, 'limit' => $limit];
        }

        $countRows = $this->db()->select("SELECT COUNT(*) AS cnt FROM `{$safeTable}` WHERE delete_time IS NOT NULL");
        $total  = (int)(((array)$countRows[0])['cnt'] ?? 0);
        $offset = ($page - 1) * $limit;
        $rows   = $this->db()->select(
            "SELECT * FROM `{$safeTable}` WHERE delete_time IS NOT NULL ORDER BY delete_time DESC LIMIT {$limit} OFFSET {$offset}"
        );

        // 每行转为含 id、delete_time、json_data 的结构
        $list = array_map(function ($r) {
            $row = (array)$r;
            return [
                'id'          => $row['id'] ?? null,
                'delete_time' => $row['delete_time'] ?? '',
                'json_data'   => json_encode($row, JSON_UNESCAPED_UNICODE),
            ];
        }, $rows);

        return [
            'list'  => $list,
            'total' => $total,
            'page'  => $page,
            'limit' => $limit,
        ];
    }

    /**
     * 销毁回收站数据（物理删除）
     *
     * @param string $table
     * @param array<array-key, mixed> $ids
     * @return bool
     */
    public function destroyRecycleData(string $table, array $ids): bool
    {
        if (empty($table) || empty($ids)) return false;

        // 表名安全校验：格式白名单 + 存在性校验
        $safeTable = $this->assertValidTableName($table);
        $this->assertTableExists($safeTable);

        // ID 强制整数化并限制批量行数，防止误操作
        $safeIds = array_values(array_unique(array_map('intval', $ids)));
        $safeIds = array_slice($safeIds, 0, TenantContext::maxAffectRows());
        if ($safeIds === []) {
            return false;
        }

        $placeholders = implode(',', array_fill(0, count($safeIds), '?'));
        $this->db()->delete("DELETE FROM `{$safeTable}` WHERE id IN ({$placeholders})", $safeIds);
        return true;
    }

    /**
     * 恢复回收站数据（将 delete_time 置为 NULL）
     *
     * @param string $table
     * @param array<array-key, mixed> $ids
     * @return bool
     */
    public function recoveryRecycleData(string $table, array $ids): bool
    {
        if (empty($table) || empty($ids)) return false;

        // 表名安全校验：格式白名单 + 存在性校验
        $safeTable = $this->assertValidTableName($table);
        $this->assertTableExists($safeTable);

        // ID 强制整数化并限制批量行数
        $safeIds = array_values(array_unique(array_map('intval', $ids)));
        $safeIds = array_slice($safeIds, 0, TenantContext::maxAffectRows());
        if ($safeIds === []) {
            return false;
        }

        $placeholders = implode(',', array_fill(0, count($safeIds), '?'));
        $this->db()->update(
            "UPDATE `{$safeTable}` SET delete_time = NULL WHERE id IN ({$placeholders})",
            $safeIds
        );
        return true;
    }

    /**
     * 优化表
     *
     * @param array<array-key, mixed> $tables
     * @return array<array-key, mixed>
     */
    public function optimizeTables(array $tables): array
    {
        // 一次性取全表名列表，逐个做白名单校验
        $knownTables = $this->getKnownTableNames();
        $results = [];
        foreach ($tables as $table) {
            try {
                $safeTable = $this->assertValidTableName((string)$table);
                $this->assertTableExists($safeTable, $knownTables);
                $this->db()->statement("OPTIMIZE TABLE `{$safeTable}`");
                $results[$safeTable] = ['success' => true];
            } catch (\Exception $e) {
                $results[(string)$table] = ['success' => false, 'message' => $e->getMessage()];
            }
        }
        return $results;
    }

    /**
     * 清理表碎片
     *
     * @param array<array-key, mixed> $tables
     * @return array<array-key, mixed>
     */
    public function cleanTableFragment(array $tables): array
    {
        // 一次性取全表名列表，逐个做白名单校验
        $knownTables = $this->getKnownTableNames();
        $results = [];
        foreach ($tables as $table) {
            try {
                $safeTable = $this->assertValidTableName((string)$table);
                $this->assertTableExists($safeTable, $knownTables);
                $this->db()->statement("OPTIMIZE TABLE `{$safeTable}`");
                $this->db()->statement("ANALYZE TABLE `{$safeTable}`");
                $results[$safeTable] = ['success' => true];
            } catch (\Exception $e) {
                $results[(string)$table] = ['success' => false, 'message' => $e->getMessage()];
            }
        }
        return $results;
    }

    protected function formatBytes(int $bytes): string
    {
        if ($bytes <= 0) return '0 B';
        if ($bytes < 1024) return $bytes . ' B';
        if ($bytes < 1024 * 1024) return round($bytes / 1024, 2) . ' KB';
        if ($bytes < 1024 * 1024 * 1024) return round($bytes / 1024 / 1024, 2) . ' MB';
        return round($bytes / 1024 / 1024 / 1024, 2) . ' GB';
    }

    /**
     * 获取当前数据库全部表名（用于表名存在性校验）
     *
     * @return array<int, string>
     */
    protected function getKnownTableNames(): array
    {
        $rows = $this->db()->select('SHOW TABLES');
        $names = [];
        foreach ($rows as $row) {
            $arr = (array) $row;
            $name = reset($arr);
            if (is_string($name) && $name !== '') {
                $names[] = $name;
            }
        }
        return $names;
    }

    /**
     * 校验表名格式合法性（仅允许字母/数字/下划线，杜绝注入）
     *
     * @param string $table 表名
     * @return string 校验通过的表名
     * @throws \RuntimeException 表名非法时抛出
     */
    protected function assertValidTableName(string $table): string
    {
        if (preg_match('/^[A-Za-z0-9_]+$/', $table) !== 1) {
            throw new \RuntimeException('非法的表名');
        }

        return $table;
    }

    /**
     * 校验表名存在于当前数据库（防止越权操作任意表）
     *
     * @param string $table 表名
     * @param array<int, string>|null $knownTables 已知表名列表（批量校验时传入避免重复查询）
     * @return void
     * @throws \RuntimeException 表不存在时抛出
     */
    protected function assertTableExists(string $table, ?array $knownTables = null): void
    {
        $known = $knownTables ?? $this->getKnownTableNames();
        if (!in_array($table, $known, true)) {
            throw new \RuntimeException("数据表不存在: {$table}");
        }
    }
}