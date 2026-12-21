<?php

declare(strict_types=1);

namespace Modules\ArchiveLibrary\Folder\Presenters;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Modules\ArchiveLibrary\File\Models\File;
use Modules\ArchiveLibrary\Folder\Models\Folder;
use BasePackage\Shared\Presenters\AbstractPresenter;
use Modules\Shared\Media\Presenters\MediaPresenter;
use Modules\Audit\Presenters\AuditPresenter;

class FolderPresenter extends AbstractPresenter
{
    private Folder $folder;
    private static ?array $auditsCache = null;
    private const FOLDER_SIZE_CACHE_PREFIX = 'folder_size:';
    private const FOLDER_SIZE_CACHE_TTL = 120; // seconds; sizes may lag uploads by up to 2 minutes
    private static ?array $fileSizesCache = null;

    public function __construct(Folder $folder)
    {
        $this->folder = $folder;
    }

    /**
     * Override collection method to prime the audit and file sizes caches
     */
    public static function collection(iterable $collection, ...$additionalParams): array
    {
        // Prime caches before processing collection
        self::primeAuditsCache(collect($collection));
        self::primeFileSizesCache(collect($collection));

        // Process collection normally
        $result = parent::collection($collection, ...$additionalParams);

        // Clear caches after processing
        self::clearAuditsCache();
        self::clearFileSizesCache();

        return $result;
    }

    /**
     * Prime the audits cache with a single query
     */
    private static function primeAuditsCache(Collection $folders): void
    {
        if ($folders->isEmpty()) {
            self::$auditsCache = [];
            return;
        }

        $folderIds = $folders->pluck('id')->toArray();

        // Get all latest audits for all folders in a single query
        $audits = \Modules\Audit\Models\Audit::whereIn('auditable_id', $folderIds)
            ->where('auditable_type', \Modules\ArchiveLibrary\Folder\Models\Folder::class)
            ->orderBy('created_at', 'desc')
            ->get()
            ->groupBy('auditable_id')
            ->map(fn($group) => $group->first())
            ->all();

        self::$auditsCache = $audits;
    }

    /**
     * Clear the audits cache
     */
    public static function clearAuditsCache(): void
    {
        self::$auditsCache = null;
    }

    /**
     * Prime the file sizes cache with a single recursive query.
     * Calculates total size of all media files for each folder including nested folders.
     */
    private static function primeFileSizesCache(Collection $folders): void
    {
        if ($folders->isEmpty()) {
            self::$fileSizesCache = [];
            return;
        }

        // The recursive size query costs 0.4-1.2s on production, so cache each
        // folder's size briefly and only run it for the folders that missed.
        $ids = $folders->pluck('id')->map(fn ($id) => (string) $id)->all();
        $sizes = [];
        $missing = [];

        foreach ($ids as $id) {
            $cached = Cache::get(self::FOLDER_SIZE_CACHE_PREFIX . $id);
            if ($cached === null) {
                $missing[] = $id;
            } else {
                $sizes[$id] = (int) $cached;
            }
        }

        if ($missing !== []) {
            $fresh = self::getRecursiveFolderFileSizes($missing);

            foreach ($missing as $id) {
                $size = (int) ($fresh[$id] ?? 0);
                $sizes[$id] = $size;
                Cache::put(self::FOLDER_SIZE_CACHE_PREFIX . $id, $size, self::FOLDER_SIZE_CACHE_TTL);
            }
        }

        self::$fileSizesCache = $sizes;
    }

    /**
     * Build a recursive CTE to fetch the total media size of all files under
     * the requested folder ids (including every descendant folder).
     */
    private static function getRecursiveFolderFileSizes(array $folderIds): array
    {
        if (empty($folderIds)) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($folderIds), '?'));

        $sql = <<<SQL
WITH RECURSIVE folder_tree AS (
    SELECT id, id AS root_id FROM folders WHERE id IN ({$placeholders})
    UNION ALL
    SELECT f.id, ft.root_id
    FROM folders f
    INNER JOIN folder_tree ft ON f.parent_id = ft.id
)
SELECT root_id, COALESCE(SUM(size), 0) AS total_size
FROM (
    SELECT ft.root_id, media.size
    FROM folder_tree ft
    JOIN files ON files.folder_id = ft.id
    JOIN media ON media.model_id = files.id
        AND media.model_type = ?
        AND media.collection_name = ?
    UNION ALL
    SELECT ft.root_id, media.size
    FROM folder_tree ft
    JOIN files ON files.folder_id = ft.id
    JOIN media ON media.file_id = files.id
) AS all_files
GROUP BY root_id
SQL;

        $bindings = array_merge(
            $folderIds,
            [File::class, 'upload']
        );

        $results = \DB::select($sql, $bindings);

        $sizes = [];
        foreach ($results as $row) {
            $sizes[$row->root_id] = (int) $row->total_size;
        }

        return $sizes;
    }

    /**
     * Clear the file sizes cache
     */
    public static function clearFileSizesCache(): void
    {
        self::$fileSizesCache = null;
    }

    protected function present(bool $isListing = false): array
    {
        $isSystemManaged = $this->folder->isSystemManaged();

        return [
            'id' => $this->folder->id,
            'name' => $this->folder->name,
            'parent_id' => $this->folder?->parent_id,
            'project_id' => $this->folder?->project_id,
            'access_type' => $this->folder->access_type,
            'status' => $this->folder->status ?? 1,
            "is_file"=>0,
            'file' => $this->folder->getFirstMedia("upload") ? (new MediaPresenter($this->folder->getFirstMedia('upload')))->getData(): null,
            'files_count' => $this->folder->files_count ?? $this->folder->files()->count(),
            "is_system"=>$isSystemManaged?1:0,
            "can_delete"=>$isSystemManaged?0:1,
            "can_update"=>$isSystemManaged?0:1,
            'size' => $this->getFolderSize(),
            "created_at"=>$this->folder->created_at,
            "updated_at"=>$this->folder->updated_at,
            "is_password"=>$this->folder->password != null?1 : 0,
            "last_log" => $this->getLastAudit(),
            'company' => $this->folder->relationLoaded('company') && $this->folder->company ? [
                'id' => $this->folder->company->id,
                'name' => $this->folder->company->name,
            ] : null,
            'company_name' => $this->folder->relationLoaded('company') && $this->folder->company
                ? $this->folder->company->name
                : null,
        ];
    }

    private function getLastAudit(): ?array
    {
        // Use cache if available
        if (self::$auditsCache !== null) {
            $lastAudit = self::$auditsCache[$this->folder->id] ?? null;
            return $lastAudit ? (new AuditPresenter($lastAudit))->getData() : null;
        }

        // Fallback to direct query if cache not primed (single item presentation)
        $lastAudit = \Modules\Audit\Models\Audit::where('auditable_id', $this->folder->id)
            ->where('auditable_type', \Modules\ArchiveLibrary\Folder\Models\Folder::class)
            ->orderBy('created_at', 'desc')
            ->first();

        return $lastAudit ? (new AuditPresenter($lastAudit))->getData() : null;
    }

    private function getFolderSize(): int
    {
        // Use cache if available
        if (self::$fileSizesCache !== null) {
            return (int) (self::$fileSizesCache[$this->folder->id] ?? 0);
        }

        // Fallback to a recursive query if cache is not primed (single item presentation)
        $sizes = self::getRecursiveFolderFileSizes([$this->folder->id]);

        return (int) ($sizes[$this->folder->id] ?? 0);
    }
}
