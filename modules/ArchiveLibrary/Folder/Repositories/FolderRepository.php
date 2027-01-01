<?php

declare(strict_types=1);

namespace Modules\ArchiveLibrary\Folder\Repositories;

use App\Exceptions\CustomException;
use BasePackage\Shared\Repositories\BaseRepository;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Mockery\Exception;
use Modules\ArchiveLibrary\File\Models\File;
use Modules\ArchiveLibrary\File\Models\UserFilePermission;
use Modules\RoleAndPermission\Access\CompanyRecords;
use Modules\RoleAndPermission\Access\ApiAccess;
use Modules\Shared\Media\Services\FileUploadService;
use Modules\User\Models\User;
use Ramsey\Uuid\UuidInterface;
use Modules\ArchiveLibrary\Folder\Models\Folder;
use Modules\ArchiveLibrary\Folder\Models\UserFolderPermission;

/**
 * @property Folder $model
 * @method Folder findOneOrFail($id)
 * @method Folder findOneByOrFail(array $data)
 */
class FolderRepository extends BaseRepository
{
    public function __construct(Folder $model, private FileUploadService $uploadedFile)
    {
        parent::__construct($model);
    }

    public function getFolderList(int $page, int $perPage = 10, ?UuidInterface $parentId = null)
    {
        $query = $this->model->query()->withCount('files');

        if ($parentId != null) {
            $query->where('parent_id', $parentId);
        } else {
            $query->whereNull('parent_id');
        }

        return $query->paginate($perPage, ['*'], 'page', $page);
    }

    public function getFolder($id): Folder
    {

        return $this->findOneByOrFail([
            'id' => $id,
        ]);
    }

    public function getChildFolders(UuidInterface $parentId, int $page = 1, int $perPage = 10)
    {
        return $this->model->query()
            ->withCount('files')
            ->where('parent_id', $parentId->toString())
            ->paginate($perPage, ['*'], 'page', $page);
    }

    public function findOrCreateEmployeeFolder(
        string $name,
        ?string $parentId,
        string $companyId,
        string $employeeGlobalId,
        bool $matchByName = true
    ): Folder {
        $attributes = [
            'company_id' => $companyId,
            'type' => 'employee',
            'employee_global_id' => $employeeGlobalId,
            'parent_id' => $parentId,
        ];

        if ($matchByName) {
            $attributes['name'] = $name;
        }

        $folder = $this->model->newQuery()
            ->withoutTenancy()
            ->where($attributes)
            ->first();

        if ($folder) {
            if (! $matchByName && $folder->name !== $name) {
                $folder->update(['name' => $name]);
            }

            return $folder->fresh();
        }

        return $this->model->newQuery()
            ->withoutTenancy()
            ->create($attributes + [
                'name' => $name,
                'project_id' => null,
                'access_type' => 'public',
                'status' => 1,
            ]);
    }

    public function createFolder(array $data, array $userIds, ?UploadedFile $file = null): Folder
    {
        try {
            $folder = $this->create($data);
            $folder->users()->attach($userIds);
            if ($file)
                $this->uploadedFile->uploadFile($folder, $file, 'upload', visibility: $folder->access_type === 'private' ? 'private' : 'public');

        } catch (Exception $e) {
            throw new CustomException(__("validation.create-not-successful"));
        }
        return $folder;
    }


    public function updateFolder(UuidInterface $id, array $data, array $userIds = [], ?UploadedFile $file = null): bool
    {
        $folder = $this->getFolder($id);

        if ($folder->isSystemManaged()) {
            throw new CustomException(__("validation.system-folder-not-editable"));
        }

        try {
            // Update folder attributes
            $updated = $this->update($id, $data);

            // Sync user relationships - this will remove old users and add new ones
            if (!empty($userIds) || $folder->access_type === 'private') {
                $folder->users()->sync($userIds);
            }
            if ($file != null) {
                $folder->clearMediaCollection('upload');
                $this->uploadedFile->uploadFile($folder, $file, 'upload', visibility: $folder->access_type === 'private' ? 'private' : 'public');
            }

            return $updated;
        } catch (\Exception $e) {
            throw new CustomException(__("validation.update-not-successful"));
        }
    }

    public function deleteFolder(UuidInterface $id): bool
    {
        $folder = $this->getFolder($id);
        if ($folder->isSystemManaged())
            throw new CustomException(__("validation.system-folder-not-editable"));
        if (count($folder->children) != 0)
            throw new CustomException(__("validation.can-not-delete-has-children"));
        if (count($folder->files) != 0)
            throw new CustomException(__("validation.can-not-delete-has-children"));

        return $this->delete($id);
    }

    public function canViewFolder($folderId, $userId): bool
    {
        $folder = $this->getFolder($folderId);

        // if ($folder->access_type === 'public') {
        return true;
        // }

        // return UserFolderPermission::where('folder_id', $folderId)
        //     ->where('user_id', $userId)
        //     ->where('permission_type', 'view')
        //     ->exists();
    }

    public function getViewableFilesInFolder($folderId, $userId): Collection
    {
        $files = File::where('folder_id', $folderId)->get();

        return $files->filter(function (File $file) use ($userId) {
            return $this->canViewFile($file->id, $userId);
        });
    }

    public function canViewFile(UuidInterface $fileId, UuidInterface $userId): bool
    {
        $file = File::find($fileId);

        // If the file is public, it's accessible to everyone
        if ($file->access_type === 'public') {
            return true;
        }

        // Check if the user has the 'view' permission for this file
        return UserFilePermission::where('user_id', $userId)
            ->where('file_id', $fileId)
            ->where('permission_type', 'view')
            ->exists();
    }

    /**
     * Somebody who is here for a project sees what is in it only. Inside a folder there is nothing to add: the folder was
     * checked, and a copied file doesn't say which project it is in.
     */
    private function inProjectOfAnswer(Builder $query, string $folderColumn, bool $insideFolder): Builder
    {
        $projectIds = ApiAccess::projectsOfAnswer();
        if ($insideFolder || $projectIds === null) {
            return $query;
        }

        return $query->where(fn (Builder $one) => $one
            ->whereIn('project_id', $projectIds)
            ->orWhereIn($folderColumn, Folder::query()->withoutGlobalScopes()->select('id')->whereIn('project_id', $projectIds)));
    }

    /** The folders to copy or move to. */
    public function paginatedForCaller(int $page, int $perPage): array
    {
        return $this->paginated([[fn (Builder $query) => $this->inProjectOfAnswer($query, 'parent_id', false)]], $page, $perPage);
    }

    public function getFoldersAndFilesByParent(
        ?string $parentId,
        $userId,
        int $page = 1,
        int $perPage = 10,
        ?string $documentType = null,
        ?bool $isFavourite = null,
        ?string $endDate = null,
        ?string $endDateFrom = null,
        ?string $endDateTo = null,
        ?string $search = null,
        string $searchType = 'all',
        ?int $branchId = null,
        ?string $sort = null,
        bool $withoutTenancy = false,
        ?string $contractualEngagementKey = null
    )
    {
        $isEmployeeLibrary = $searchType === 'employee';
        $effectiveSearchType = $isEmployeeLibrary ? 'all' : $searchType;
        $hasParent = $parentId !== null && $parentId !== '';
        $isSearching = $search !== null && $search !== '';

        // A project that another company shares has its folders in that company
        $folderQuery = $withoutTenancy
            ? CompanyRecords::ofCaller($this->model->query())
            : $this->model->query();
        $folderQuery = $this->inProjectOfAnswer($folderQuery, 'parent_id', $hasParent && ! $isSearching);

        if ($isEmployeeLibrary) {
            $folderQuery->where('type', 'employee');
        } else {
            $folderQuery->where(function ($query) {
                $query->whereNull('type')
                    ->orWhere('type', '!=', 'employee');
            });
        }

        $folderQuery = $folderQuery->when(!request()->has("project_id") && !request()->has("is_project") && !request()->has("contractual_engagement_key")
        ,function($query){
           $query->whereNull("project_id");
        })->when(request()->has("is_project") && $parentId == null,function ($query){
            $query->whereNotNull("project_id");
        })->when(!empty($contractualEngagementKey), function ($query) use ($contractualEngagementKey) {
            $query->whereHas('project', function ($q) use ($contractualEngagementKey) {
                $q->whereHas('contractualEngagement', function ($ce) use ($contractualEngagementKey) {
                    $ce->where('code', $contractualEngagementKey);
                });
            });
        });
//        })->when(request()->has("project_id"),function($query){
//            $query->where("project_id",request()->get("project_id"));
//        });

        $fileQueryBase = $withoutTenancy
            ? CompanyRecords::ofCaller(File::query())
            : File::query();
        $fileQueryBase = $this->inProjectOfAnswer($fileQueryBase, 'folder_id', $hasParent && ! $isSearching);

        if ($isEmployeeLibrary) {
            $fileQueryBase->where('type', 'employee');
        } else {
            $fileQueryBase->where(function ($query) {
                $query->whereNull('type')
                    ->orWhere('type', '!=', 'employee');
            });
        }

        // Check password first if parent folder is provided (skip during global search)
        if ($hasParent && !$isSearching) {
            $folder = (clone $folderQuery)->where('id', $parentId)->first();
            if ($folder && $folder->password != null && (!request()->has("password") || !Hash::check(request()->get("password"), $folder->password))) {
                throw new CustomException(__("validation.access-denied"));
            }
        }

        // Check if any file-specific filter is provided (search is NOT file-specific — it applies to folders too)
        $hasFileFilters = $documentType !== null
            || $isFavourite !== null
            || $endDate !== null
            || $endDateFrom !== null
            || $endDateTo !== null
            || $branchId !== null;

        // If file filters are provided, return empty folders array
        if ($hasFileFilters) {
            $folders = collect();
        } else {
            // Query folders based on parent_id
            $foldersQuery = (clone $folderQuery)->with('company')->withCount([
                'files' => function ($q) use ($withoutTenancy, $isEmployeeLibrary) {
                    if ($withoutTenancy) {
                        $q->withoutTenancy();
                    }

                    if ($isEmployeeLibrary) {
                        $q->where('type', 'employee');
                    } else {
                        $q->where(function ($query) {
                            $query->whereNull('type')
                                ->orWhere('type', '!=', 'employee');
                        });
                    }
                },
            ]);

            if ($hasParent && !$isSearching) {
                $foldersQuery->where('parent_id', $parentId);
            }
            elseif (!$isSearching) {
                $foldersQuery->whereNull('parent_id');
            }

            // Apply search filter to folders by name
            if ($isSearching) {
                $foldersQuery->where('name', 'LIKE', '%' . $search . '%');
            }

            // Get all folders with files count
            $allFolders = $foldersQuery->get();

            // Filter folders based on access type and permissions
            // One query for all private folders instead of one exists() per folder.
            $privateFolderIds = $allFolders->where('access_type', '!=', 'public')->pluck('id')->all();
            $permittedFolderIds = $privateFolderIds === []
                ? []
                : array_flip(UserFolderPermission::where('user_id', $userId)
                    ->whereIn('folder_id', $privateFolderIds)
                    ->pluck('folder_id')
                    ->all());

            $folders = $allFolders->filter(function ($folder) use ($permittedFolderIds) {
                return $folder->access_type === 'public' || isset($permittedFolderIds[$folder->id]);
            })->values();

            // Apply sorting to folders if sort parameter is provided
            if ($sort !== null) {
                if ($sort === 'asc') {
                    $folders = $folders->sortBy('name')->values();
                } elseif ($sort === 'desc') {
                    $folders = $folders->sortByDesc('name')->values();
                }
            }
        }

        // Query files based on parent_id (folder_id)
        $filesQuery = (clone $fileQueryBase)->with('company');

        if ($hasParent && !$isSearching) {
            $filesQuery->where('folder_id', $parentId);
        }elseif (!$isSearching && ($isEmployeeLibrary || !$hasFileFilters))
        {
            $filesQuery->whereNull('folder_id');

        }

        if (!empty($contractualEngagementKey)) {
            $filesQuery->whereHas('project', function ($q) use ($contractualEngagementKey) {
                $q->whereHas('contractualEngagement', function ($ce) use ($contractualEngagementKey) {
                    $ce->where('code', $contractualEngagementKey);
                });
            });
        }

        // Filter by document type (MIME type) if provided
        if ($documentType !== null && $documentType !== 'fav') {
            $mimeTypeMap = [
                'pdf' => 'application/pdf',
                'png' => 'image/png',
                'jpg' => 'image/jpeg',
                'jpeg' => 'image/jpeg',
                'doc' => 'application/msword',
                'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                'xls' => 'application/vnd.ms-excel',
                'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'txt' => 'text/plain',
                'zip' => 'application/zip',
                'rar' => 'application/x-rar-compressed',
                'csv' => 'text/csv',
            ];

            $mimeType = $mimeTypeMap[$documentType] ?? null;

            if ($mimeType) {
                $filesQuery->whereHas('media', function ($query) use ($mimeType) {
                    $query->where('mime_type', $mimeType);
                });
            }
        }

        // Filter by favourite status if provided
        if ($isFavourite !== null && $isFavourite === true) {
            $filesQuery->whereHas('favouritedByUsers', function ($query) use ($userId) {
                $query->where('user_id', $userId);
            });
        }

        // Filter by end_date if provided
        if ($endDate !== null) {
            // Exact date match
            $filesQuery->whereDate('end_date', $endDate);
        } elseif ($endDateFrom !== null || $endDateTo !== null) {
            // Date range filter
            if ($endDateFrom !== null) {
                $filesQuery->whereDate('end_date', '>=', $endDateFrom);
            }
            if ($endDateTo !== null) {
                $filesQuery->whereDate('end_date', '<=', $endDateTo);
            }
        }

        // Apply search filter based on search type
        if ($search !== null && $search !== '') {
            $filesQuery->where(function ($query) use ($search, $effectiveSearchType) {
                if ($effectiveSearchType === 'name') {
                    // Search only in name
                    $query->where('name', 'LIKE', '%' . $search . '%');
                } elseif ($effectiveSearchType === 'reference_number') {
                    // Search only in reference_number
                    $query->where('reference_number', 'LIKE', '%' . $search . '%');
                }
                else {
                    // Search in both name and reference_number (type = 'all')
                    $query->where('name', 'LIKE', '%' . $search . '%')
                          ->orWhere('reference_number', 'LIKE', '%' . $search . '%');
                }
            });
        }

        // Filter by branch_id (management_hierarchy_id) if provided
        if ($branchId !== null) {
            $filesQuery->where('management_hierarchy_id', $branchId);
        }


        // Get all files
        $allFiles = $filesQuery->get();

        // Filter files based on access type and permissions
        // One query for all private files instead of one exists() per file.
        $privateFileIds = $allFiles->where('access_type', '!=', 'public')->pluck('id')->all();
        $permittedFileIds = $privateFileIds === []
            ? []
            : array_flip(UserFilePermission::where('user_id', $userId)
                ->whereIn('file_id', $privateFileIds)
                ->pluck('file_id')
                ->all());

        $files = $allFiles->filter(function ($file) use ($permittedFileIds) {
            return $file->access_type === 'public' || isset($permittedFileIds[$file->id]);
        })->values();

        // Apply sorting to files if sort parameter is provided
        if ($sort !== null) {
            if ($sort === 'asc') {
                $files = $files->sortBy('name')->values();
            } elseif ($sort === 'desc') {
                $files = $files->sortByDesc('name')->values();
            }
        }
        // Calculate total items and pagination
        $totalFolders = $folders->count();
        $totalFiles = $files->count();
        $totalItems = $totalFolders + $totalFiles;
        $page = max(1, $page);
        $perPage = max(1, $perPage);
        $totalPages = $totalItems > 0 ? (int) ceil($totalItems / $perPage) : 0;
        $page = $totalPages > 0 ? min($page, $totalPages) : 1;
        $offset = ($page - 1) * $perPage;

        // Determine how many folders and files to include in this page
        $paginatedFolders = collect();
        $paginatedFiles = collect();

        if ($offset < $totalFolders) {
            // We're still showing folders
            $foldersToTake = min($perPage, $totalFolders - $offset);
            $paginatedFolders = $folders->slice($offset, $foldersToTake);

            // If we have room for files on this page
            $remainingSlots = $perPage - $foldersToTake;
            if ($remainingSlots > 0) {
                $paginatedFiles = $files->slice(0, $remainingSlots);
            }
        } else {
            // We're past all folders, showing only files
            $fileOffset = $offset - $totalFolders;
            $paginatedFiles = $files->slice($fileOffset, $perPage);
        }

        return [
            'folders' => $paginatedFolders->values(),
            'files' => $paginatedFiles->values(),
            'pagination' => [
                'total' => $totalItems,
                'per_page' => $perPage,
                'current_page' => $page,
                'last_page' => $totalPages,
                'from' => $totalItems > 0 ? $offset + 1 : 0,
                'to' => min($offset + $perPage, $totalItems),
            ],
        ];
    }


    public function getUsersAllowedByFolderId($folderId)
    {
        $userIds = UserFolderPermission::where('folder_id', $folderId)->pluck("user_id")->toArray();
        if (count($userIds)) {
            return User::query()->whereIn("id", $userIds)->get();
        } else {
            return User::query()->where("company_id", tenant("id"))->get();
        }
    }
}
