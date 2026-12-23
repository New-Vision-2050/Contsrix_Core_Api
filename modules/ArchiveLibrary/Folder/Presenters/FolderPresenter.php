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
    private const FOLDER_SIZE_FRESH_SECONDS = 120; // older entries are served, then refreshed after the response
    private const FOLDER_SIZE_KEEP_SECONDS = 86400; // how long a (possibly stale) size is kept
    private const FOLDER_SIZE_REFRESH_LOCK_SECONDS = 60;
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

        // Computing a folder's size walks its whole subtree (seconds for big
        // projects), so sizes are cached stale-while-revalidate: an entry older
        // than FOLDER_SIZE_FRESH_SECONDS is still served, and is recomputed
        // after the response. Only a folder never seen before is computed inline.
        $ids = $folders->pluck('id')->map(fn ($id) => (string) $id)->all();
        $sizes = [];
        $missing = [];
        $stale = [];
        $now = time();

        foreach ($ids as $id) {
            $entry = Cache::get(self::FOLDER_SIZE_CACHE_PREFIX . $id);

            if (! is_array($entry) || ! isset($entry['size'], $entry['at'])) {
                $missing[] = $id;
                continue;
            }

            $sizes[$id] = (int) $entry['size'];

            if ($now - (int) $entry['at'] > self::FOLDER_SIZE_FRESH_SECONDS) {
                $stale[] = $id;
            }
        }

        if ($missing !== []) {
            $sizes += self::computeAndCacheFolderSizes($missing);
        }

        if ($stale !== []) {
            // Skip folders another request is already refreshing.
            $stale = array_values(array_filter(
                $stale,
                fn (string $id): bool => Cache::add(
                    self::FOLDER_SIZE_CACHE_PREFIX . 'refreshing:' . $id,
                    1,
                    self::FOLDER_SIZE_REFRESH_LOCK_SECONDS
                )
            ));

            if ($stale !== []) {
                defer(static function () use ($stale): void {
                    self::computeAndCacheFolderSizes($stale);
                });
            }
        }

        self::$fileSizesCache = $sizes;
    }

    /**
     * @param array<int, string> $ids
     * @return array<string, int>
     */
    private static function computeAndCacheFolderSizes(array $ids): array
    {
        $fresh = self::getRecursiveFolderFileSizes($ids);
        $sizes = [];

        foreach ($ids as $id) {
            $size = (int) ($fresh[$id] ?? 0);
            $sizes[$id] = $size;
            Cache::put(
                self::FOLDER_SIZE_CACHE_PREFIX . $id,
                ['size' => $size, 'at' => time()],
                self::FOLDER_SIZE_KEEP_SECONDS
            );
        }

        return $sizes;
    }

    /**
     * Total media size of all files under each requested folder (including
     * every descendant folder).
     *
     * This used to be one recursive CTE joining folders -> files -> media on
     * column pairs, which took 0.4-1.2s (max 2.7s) on production. It now walks
     * the folder tree level by level with `parent_id IN (...)` lookups on the
     * indexed column, then sums media per folder with two grouped queries.
     *
     * @param array<int, string> $folderIds
     * @return array<string, int> root folder id => total size in bytes
     */
    private static function getRecursiveFolderFileSizes(array $folderIds): array
    {
        $folderIds = array_values(array_unique(array_map('strval', $folderIds)));

        if ($folderIds === []) {
            return [];
        }

        // Walk the tree downwards, remembering each folder's parent.
        $parentOf = [];
        $known = array_fill_keys($folderIds, true);
        $frontier = $folderIds;

        for ($depth = 0; $frontier !== [] && $depth < 50; $depth++) {
            $next = [];

            foreach (array_chunk($frontier, 1000) as $chunk) {
                $rows = \DB::table('folders')
                    ->whereIn('parent_id', $chunk)
                    ->get(['id', 'parent_id']);

                foreach ($rows as $row) {
                    $childId = (string) $row->id;
                    $parentOf[$childId] = (string) $row->parent_id;

                    if (! isset($known[$childId])) {
                        $known[$childId] = true;
                        $next[] = $childId;
                    }
                }
            }

            $frontier = $next;
        }

        // folder id => requested roots it belongs to (itself and any requested ancestor).
        $requested = array_fill_keys($folderIds, true);
        $rootsOf = [];
        foreach (array_keys($known) as $folderId) {
            $cursor = (string) $folderId;
            $guard = 0;

            while ($cursor !== null && $guard++ < 60) {
                if (isset($requested[$cursor])) {
                    $rootsOf[$folderId][$cursor] = true;
                }

                $cursor = $parentOf[$cursor] ?? null;
            }
        }

        // Size per folder (own files only), from both media linkage styles.
        $perFolder = [];
        foreach (array_chunk(array_keys($rootsOf), 1000) as $chunk) {
            $viaModel = \DB::table('files')
                ->join('media', function ($join): void {
                    $join->on('media.model_id', '=', 'files.id')
                        ->where('media.model_type', '=', File::class)
                        ->where('media.collection_name', '=', 'upload');
                })
                ->whereIn('files.folder_id', $chunk)
                ->groupBy('files.folder_id')
                ->selectRaw('files.folder_id as folder_id, COALESCE(SUM(media.size), 0) as total_size')
                ->get();

            $viaFileId = \DB::table('files')
                ->join('media', 'media.file_id', '=', 'files.id')
                ->whereIn('files.folder_id', $chunk)
                ->groupBy('files.folder_id')
                ->selectRaw('files.folder_id as folder_id, COALESCE(SUM(media.size), 0) as total_size')
                ->get();

            foreach ([$viaModel, $viaFileId] as $rows) {
                foreach ($rows as $row) {
                    $key = (string) $row->folder_id;
                    $perFolder[$key] = ($perFolder[$key] ?? 0) + (int) $row->total_size;
                }
            }
        }

        $sizes = [];
        foreach ($rootsOf as $folderId => $roots) {
            $own = $perFolder[$folderId] ?? 0;

            foreach ($roots as $root => $_) {
                $sizes[$root] = ($sizes[$root] ?? 0) + $own;
            }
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
