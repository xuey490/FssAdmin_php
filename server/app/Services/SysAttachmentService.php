<?php

declare(strict_types=1);

/**
 * 附件管理服务
 *
 * @package App\Services
 * @author  Genie
 * @date    2026-03-12
 */

namespace App\Services;

use App\Models\SysAttachment;
use App\Models\SysAttachmentCategory;
use App\Models\SysConfig;
use App\Dao\SysAttachmentDao;
use App\Dao\SysAttachmentCategoryDao;
use Framework\Basic\BaseService;

/**
 * SysAttachmentService 附件管理服务
  * @extends BaseService<SysAttachmentDao>
 */
class SysAttachmentService extends BaseService
{
    /**
     * @return mixed
     */
    protected SysAttachmentDao $attachmentDao;
    /**
     * @return mixed
     */
    protected SysAttachmentCategoryDao $categoryDao;

    /**
     * @return mixed
     */
    public function __construct()
    {
        parent::__construct();
        $this->attachmentDao = new SysAttachmentDao();
        $this->categoryDao   = new SysAttachmentCategoryDao();
    }

    // ==================== 分类管理 ====================

    /**
     * 获取分类列表（带树形结构可选）
     *
     * @param array<array-key, mixed> $params
     * @return array<array-key, mixed>
     */
    public function getCategoryList(array $params): array
    {
        // 树形结构
        if (!empty($params['tree'])) {
            return SysAttachmentCategory::buildTree(0);
        }

        $query = SysAttachmentCategory::query()->whereNull('delete_time');

        if (!empty($params['category_name'])) {
            $query->where('category_name', 'like', '%' . $params['category_name'] . '%');
        }

        /** @var \Illuminate\Database\Eloquent\Collection<int, SysAttachmentCategory> $categories */
        $categories = $query->orderBy('sort')->get();
        return $categories->map(function (SysAttachmentCategory $item) {
            $arr = $item->toArray();
            $arr['label'] = $item->category_name;
            $arr['value'] = $item->id;
            return $arr;
        })->toArray();
    }

    /**
     * 获取分类详情
     */
    /**
     * @return array<array-key, mixed>|null
     */
    public function getCategoryDetail(int $id): ?array
    {
        $category = SysAttachmentCategory::find($id);
        return $category ? $category->toArray() : null;
    }

    /**
     * 创建分类
     *
     * @param array<array-key, mixed> $data
     * @param int $operator
     * @return SysAttachmentCategory
     */
    public function createCategory(array $data, int $operator = 0): SysAttachmentCategory
    {
        // 计算 level
        $parentId = (int)($data['parent_id'] ?? 0);
        if ($parentId > 0) {
            $parent = SysAttachmentCategory::find($parentId);
            $data['level'] = ($parent ? $parent->level : '0,') . $parentId . ',';
        } else {
            $data['level'] = '0,';
        }

        $data['created_by'] = $operator;
        $data['updated_by'] = $operator;

        return SysAttachmentCategory::create($data);
    }

    /**
     * 更新分类
     *
     * @param int $id
     * @param array<array-key, mixed> $data
     * @param int $operator
     * @return bool
     */
    public function updateCategory(int $id, array $data, int $operator = 0): bool
    {
        $category = SysAttachmentCategory::find($id);
        if (!$category) {
            throw new \Exception('分类不存在');
        }

        if (isset($data['parent_id'])) {
            $parentId = (int)$data['parent_id'];
            if ($parentId === $id) {
                throw new \Exception('上级分类不能是当前分类本身');
            }

            if ($parentId > 0) {
                $parent = SysAttachmentCategory::find($parentId);
                if ($parent) {
                    $currentLevelStr = $category->level . $category->id . ',';
                    if (str_starts_with($parent->level, $currentLevelStr)) {
                        throw new \Exception('上级分类不能是当前分类的子分类');
                    }
                    $data['level'] = $parent->level . $parentId . ',';
                } else {
                    $data['level'] = '0,';
                }
            } else {
                $data['level'] = '0,';
            }
        }

        $data['updated_by'] = $operator;
        $category->fill($data);
        return $category->save();
    }

    /**
     * 删除分类
     *
     * @param int|string $id
     * @return bool
     */
    public function deleteCategory(int|string $id): bool
    {
        $category = SysAttachmentCategory::find($id);
        if (!$category) {
            return false;
        }

        if ($category->hasChildren()) {
            throw new \Exception('该分类下存在子分类，无法删除');
        }

        if ($category->hasAttachments()) {
            throw new \Exception('该分类下存在附件，无法删除');
        }

        return (bool)$category->delete();
    }

    // ==================== 附件管理 ====================

    /**
     * 获取附件列表
     *
     * @param array<array-key, mixed> $params
     * @return array<array-key, mixed>
     */
    public function getList(array $params): array
    {
        $page   = max(1, (int)($params['page'] ?? 1));
        $limit  = max(1, (int)($params['limit'] ?? 20));

        $query = SysAttachment::query();

        if (!empty($params['category_id'])) {
            $query->where('category_id', (int)$params['category_id']);
        }

        if (!empty($params['origin_name'])) {
            $query->where('origin_name', 'like', '%' . $params['origin_name'] . '%');
        }

        if (!empty($params['storage_mode'])) {
            $query->where('storage_mode', (int)$params['storage_mode']);
        }

        // 排序
        $orderField = $params['orderField'] ?? 'create_time';
        $orderType  = $params['orderType'] ?? 'desc';
        $allowOrder = ['create_time', 'size_byte', 'origin_name'];
        if (!in_array($orderField, $allowOrder)) {
            $orderField = 'create_time';
        }
        $query->orderBy($orderField, $orderType === 'asc' ? 'asc' : 'desc');

        $total = $query->count();
        $list  = $query->offset(($page - 1) * $limit)
            ->limit($limit)
            ->get()
            ->toArray();

        return [
            'list'  => $this->decorateUrls($list),
            'total' => $total,
            'page'  => $page,
            'size'  => $limit,
        ];
    }

    /**
     * 获取附件详情
     *
     * @return array<array-key, mixed>|null
     */
    public function getDetail(int $id): ?array
    {
        $attachment = SysAttachment::find($id);
        return $attachment ? $this->decorateUrl($attachment->toArray()) : null;
    }

    /**
     * 读取 group_id=2 的上传配置，返回 key=>value 映射
     *
     * @return array<array-key, mixed>
     */
    protected function getUploadConfig(): array
    {
        $rows = SysConfig::where('group_id', 2)->get();
        $cfg  = [];
        foreach ($rows as $row) {
            $cfg[$row->key] = $row->value;
        }
        return $cfg;
    }

    /**
     * 上传附件（接收 Symfony UploadedFile）
     * 校验规则从 sa_system_config group_id=2 读取
     *
     * @param mixed  $file       Symfony UploadedFile
     * @param int    $categoryId 分类ID
     * @param int    $operator   操作人ID
     * @param string $mode       'image' 仅图片 | 'file' 图片+文件合并
     * @return array<array-key, mixed>
     */
    public function upload($file, int $categoryId = 0, int $operator = 0, string $mode = 'image'): array
    {
        if (!$file || !$file->isValid()) {
            throw new \Exception('无效的上传文件');
        }

        // 读取系统上传配置
        $cfg = $this->getUploadConfig();

        // 图片允许后缀
        $imageSuffixes = !empty($cfg['upload_allow_ext'])
            ? array_map('trim', explode(',', strtolower($cfg['upload_allow_ext'])))
            : ['jpg', 'jpeg', 'png', 'gif', 'webp'];

        // 图片允许 MIME
        $imageMimes = !empty($cfg['upload_allow_mime'])
            ? array_map('trim', explode(',', strtolower($cfg['upload_allow_mime'])))
            : ['image/jpeg', 'image/jpg', 'image/png', 'image/gif', 'image/webp'];

        // 文件模式：额外允许的后缀（逗号分隔）
        $fileSuffixes = !empty($cfg['upload_file_ext'])
            ? array_map('trim', explode(',', strtolower($cfg['upload_file_ext'])))
            : ['pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'txt', 'zip', 'rar', 'mp4', 'mp3'];

        // 文件模式：额外允许的 MIME
        $fileMimes = !empty($cfg['upload_file_mime'])
            ? array_map('trim', explode(',', strtolower($cfg['upload_file_mime'])))
            : [
                'application/pdf',
                'application/msword',
                'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                'application/vnd.ms-excel',
                'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'application/vnd.ms-powerpoint',
                'application/vnd.openxmlformats-officedocument.presentationml.presentation',
                'text/plain',
                'application/zip',
                'application/x-rar-compressed',
                'application/x-rar',
                'video/mp4',
                'audio/mpeg',
            ];

        // 根据 mode 合并允许列表
        if ($mode === 'file') {
            $allowSuffixes = array_unique(array_merge($imageSuffixes, $fileSuffixes));
            $allowMimes    = array_unique(array_merge($imageMimes, $fileMimes));
        } else {
            // 默认 image 模式，只允许图片
            $allowSuffixes = $imageSuffixes;
            $allowMimes    = $imageMimes;
        }

        // 最大文件大小（单位 MB，默认 10）
        $maxSizeMB = isset($cfg['upload_max_size']) ? (float)$cfg['upload_max_size'] : 10;

        // 磁盘相对 public/，默认 uploads（不要把 /api/uploads 写进落盘路径）
        $storageRoot = !empty($cfg['upload_local_path'])
            ? trim((string) $cfg['upload_local_path'], '/')
            : 'uploads';
        if ($storageRoot === '') {
            $storageRoot = 'uploads';
        }

        // ---- 校验后缀 ----
        $suffix = strtolower($file->getClientOriginalExtension());
        if (!in_array($suffix, $allowSuffixes, true)) {
            throw new \Exception('不支持的文件类型，允许：' . implode(', ', $allowSuffixes));
        }

        // ---- 校验真实 MIME（finfo 读魔数，防伪造）----
        $finfo    = new \finfo(FILEINFO_MIME_TYPE);
        $mimeType = $finfo->file($file->getPathname());
        if (!in_array(strtolower($mimeType), $allowMimes, true)) {
            throw new \Exception('文件 MIME 类型不被允许：' . $mimeType);
        }

        // ---- 校验文件大小 ----
        $sizeByte = $file->getSize();
        if ($sizeByte > $maxSizeMB * 1024 * 1024) {
            throw new \Exception("文件大小超出限制，最大允许 {$maxSizeMB}MB");
        }

        $originName = $file->getClientOriginalName();
        $sizeInfo   = $this->formatFileSize($sizeByte);
        $hash       = md5_file($file->getPathname());

        // 秒传：按当前 APP_URL + public_uri 重算 url，避免吐出历史 8080 /api/uploads
        $existing = $this->attachmentDao->findByHash($hash);
        if ($existing) {
            $freshUrl = $this->buildPublicUrl(
                $this->datePathFromAttachment($existing),
                (string) $existing->object_name
            );
            if ($existing->url !== $freshUrl) {
                $existing->url = $freshUrl;
                $existing->save();
            }
            return $this->decorateUrl($existing->toArray());
        }

        // 生成存储路径
        $datePath    = date('Y/m/d');
        $objectName  = uniqid('', true) . '.' . $suffix;
        $storagePath = $storageRoot . '/' . $datePath;
        $absDir      = base_path('public/' . $storagePath);

        if (!is_dir($absDir)) {
            mkdir($absDir, 0755, true);
        }

        $file->move($absDir, $objectName);

        $url = $this->buildPublicUrl($datePath, $objectName);

        $attachment = new SysAttachment();
        $attachment->category_id = $categoryId ?: 1;
        $attachment->storage_mode = SysAttachment::STORAGE_LOCAL;
        $attachment->origin_name = $originName;
        $attachment->object_name = $objectName;
        $attachment->hash = $hash;
        $attachment->mime_type = $mimeType;
        $attachment->storage_path = $storagePath;
        $attachment->suffix = $suffix;
        $attachment->size_byte = $sizeByte;
        $attachment->size_info = $sizeInfo;
        $attachment->url = $url;
        $attachment->created_by = $operator;
        $attachment->updated_by = $operator;
        $attachment->save();

        return $this->decorateUrl($attachment->toArray());
    }

    /**
     * 更新附件名称
     */
        /**
         */
    public function updateName(int $id, string $originName, int $operator = 0): bool
    {
        $attachment = SysAttachment::find($id);
        if (!$attachment) {
            throw new \Exception('附件不存在');
        }

        $attachment->origin_name = $originName;
        $attachment->updated_by  = $operator;
        return $attachment->save();
    }

    /**
     * 批量移动附件到分类
     *
     * @param array<array-key, mixed> $ids
     */
    public function moveToCategory(array $ids, int $categoryId, int $operator = 0): int
    {
        return SysAttachment::whereIn('id', $ids)->update([
            'category_id' => $categoryId,
            'updated_by'  => $operator,
        ]);
    }

    /**
     * 删除附件（含物理文件）
     */
    public function delete(int|string $id): bool
    {
        $attachment = SysAttachment::find($id);
        if (!$attachment) {
            return false;
        }

        // 先删记录再删物理文件：若先删文件后记录删除失败，
        // 记录会指向已缺失的文件（死链）。删记录失败时物理文件仍在，可重试。
        $deleted = (bool)$attachment->delete();
        if (!$deleted) {
            return false;
        }

        if ($attachment->storage_mode === SysAttachment::STORAGE_LOCAL && $attachment->storage_path) {
            $filePath = base_path('public/' . $attachment->storage_path . '/' . $attachment->object_name);
            if (file_exists($filePath)) {
                @unlink($filePath);
            }
        }

        return true;
    }

    /**
     * 批量删除附件
     *
     * @param array<array-key, mixed> $ids
     */
    public function batchDelete(array $ids): int
    {
        // 批量查询 → 批量软删 → 批量清理物理文件，替代逐条 delete 的 N+1
        $attachments = SysAttachment::whereIn('id', $ids)->get();
        if ($attachments->isEmpty()) {
            return 0;
        }

        $count = (int) SysAttachment::whereIn('id', $attachments->pluck('id')->all())->delete();

        // 事务提交后清理本地物理文件（记录已删，文件失败不阻塞返回）
        foreach ($attachments as $attachment) {
            if ($attachment->storage_mode === SysAttachment::STORAGE_LOCAL && $attachment->storage_path) {
                $filePath = base_path('public/' . $attachment->storage_path . '/' . $attachment->object_name);
                if (file_exists($filePath)) {
                    @unlink($filePath);
                }
            }
        }

        return $count;
    }

    /**
     * 获取存储统计
     *
     * @return array<array-key, mixed>
     */
    public function getStorageStats(): array
    {
        $totalSize  = (int)SysAttachment::sum('size_byte');
        $totalCount = SysAttachment::count();

        $typeStats = SysAttachment::selectRaw('suffix, count(*) as count, sum(size_byte) as size')
            ->groupBy('suffix')
            ->orderByRaw('sum(size_byte) desc')
            ->limit(10)
            ->get()
            ->toArray();

        return [
            'total_size'     => $totalSize,
            'total_count'    => $totalCount,
            'formatted_size' => $this->formatFileSize($totalSize),
            'type_stats'     => $typeStats,
        ];
    }

    // ==================== 辅助方法 ====================

    protected function formatFileSize(int $size): string
    {
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $i = 0;
        while ($size >= 1024 && $i < count($units) - 1) {
            $size /= 1024;
            $i++;
        }
        return round($size, 2) . ' ' . $units[$i];
    }

    private function publicUri(): string
    {
        $uri = trim((string) config('upload.public_uri', '/api/uploads'));
        if ($uri === '') {
            $uri = '/api/uploads';
        }

        return '/' . trim($uri, '/');
    }

    private function publicDomain(): string
    {
        $domain = trim((string) config('upload.public_domain', ''));
        if ($domain === '') {
            $domain = (string) config('app.url', 'http://localhost:8000');
        }

        return rtrim($domain, '/');
    }

    private function buildPublicUrl(string $datePath, string $objectName): string
    {
        return $this->publicDomain() . $this->publicUri() . '/' . trim($datePath, '/') . '/' . ltrim($objectName, '/');
    }

    /**
     * 从附件记录解析 Y/m/d 目录。
     */
    private function datePathFromAttachment(SysAttachment $attachment): string
    {
        $storagePath = trim((string) $attachment->storage_path, '/');
        if (preg_match('#(\d{4}/\d{2}/\d{2})$#', $storagePath, $m) === 1) {
            return $m[1];
        }
        $url = (string) $attachment->url;
        if (preg_match('#(\d{4}/\d{2}/\d{2})/[^/]+$#', $url, $m) === 1) {
            return $m[1];
        }

        return date('Y/m/d');
    }

    /**
     * 把历史 /api/uploads/ 与 /uploads/ 统一成当前 upload.public_uri。
     */
    private function rewritePublicUrl(string $url): string
    {
        if ($url === '') {
            return $url;
        }

        $target = $this->publicUri() . '/';
        $prefixes = ['/api/uploads/', '/uploads/'];
        usort($prefixes, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));

        foreach ($prefixes as $prefix) {
            if (! str_contains($url, $prefix)) {
                continue;
            }
            if ($prefix === $target) {
                return $url;
            }

            return str_replace($prefix, $target, $url);
        }

        return $url;
    }

    /**
     * @param array<array-key, mixed> $row
     * @return array<array-key, mixed>
     */
    private function decorateUrl(array $row): array
    {
        if (isset($row['url']) && is_string($row['url'])) {
            $row['url'] = $this->rewritePublicUrl($row['url']);
        }

        return $row;
    }

    /**
     * @param list<array<array-key, mixed>> $list
     * @return list<array<array-key, mixed>>
     */
    private function decorateUrls(array $list): array
    {
        $out = [];
        foreach ($list as $row) {
            $out[] = $this->decorateUrl($row);
        }

        return $out;
    }
}