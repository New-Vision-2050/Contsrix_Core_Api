<?php

use Illuminate\Support\Facades\Route;
use Modules\RoleAndPermission\Enums\Permission;
use Modules\Shared\JobType\Controllers\JobTypeController;
use Stancl\Tenancy\Middleware\InitializeTenancyByRequestData;

Route::get('/export', [JobTypeController::class, 'export'])->name('job-type.export')->permission(Permission::ORGANIZATION_JOB_TYPE_EXPORT());

Route::group(['middleware' => ['auth:api', InitializeTenancyByRequestData::class]], function () {
    Route::get('/', [JobTypeController::class, 'index'])->permission(Permission::ORGANIZATION_JOB_TYPE_LIST());
    Route::get('/list', [JobTypeController::class, 'listSimple'])->permission(
        Permission::ORGANIZATION_JOB_TYPE_LIST(),
        Permission::ORGANIZATION_JOB_TITLE_CREATE(),
        Permission::ORGANIZATION_JOB_TITLE_UPDATE(),
        Permission::PROFILE_EMPLOYMENT_INFO_UPDATE(),
        Permission::ORGANIZATION_MANAGEMENT_CREATE(),
        Permission::ORGANIZATION_MANAGEMENT_UPDATE(),
        Permission::ORGANIZATION_DEPARTMENT_CREATE(),
        Permission::ORGANIZATION_DEPARTMENT_UPDATE(),
    );
    Route::post('/export', [JobTypeController::class, 'export'])->name('job-type.export.auth')->permission(Permission::ORGANIZATION_JOB_TYPE_EXPORT());
    Route::post('/', [JobTypeController::class, 'store'])->permission(Permission::ORGANIZATION_JOB_TYPE_CREATE());
    Route::get('/{id}', [JobTypeController::class, 'show'])->permission(Permission::ORGANIZATION_JOB_TYPE_VIEW());
    Route::put('/{id}', [JobTypeController::class, 'update'])->permission(Permission::ORGANIZATION_JOB_TYPE_UPDATE());
    Route::delete('/{id}', [JobTypeController::class, 'delete'])->permission(Permission::ORGANIZATION_JOB_TYPE_DELETE());
    Route::patch('/{id}/status', [JobTypeController::class, 'changeStatus'])->permission(Permission::ORGANIZATION_JOB_TYPE_UPDATE());
});
