<?php

use Illuminate\Support\Facades\Route;
use Modules\UserInfo\EmploymentContract\Controllers\EmploymentContractController;
use Modules\RoleAndPermission\Enums\Permission;
use Modules\RoleAndPermission\Middleware\BriefUnless;

Route::group(['middleware' => ['auth:api',\Stancl\Tenancy\Middleware\InitializeTenancyByRequestData::class]], function () {
    Route::get('/user/{id?}', [EmploymentContractController::class, 'index'])
        // The salary form works out the hourly rate from the working hours.
        ->permission(Permission::PROFILE_CONTRACT_WORK_VIEW(), Permission::PROFILE_SALARY_INFO_VIEW(), Permission::PROFILE_SALARY_INFO_UPDATE())
        ->middleware(BriefUnless::holds(Permission::PROFILE_CONTRACT_WORK_VIEW()));
    Route::post('/', [EmploymentContractController::class, 'store'])->permission(Permission::PROFILE_CONTRACT_WORK_UPDATE());
    Route::get('/{id}', [EmploymentContractController::class, 'show'])->permission(Permission::PROFILE_CONTRACT_WORK_VIEW());
    Route::put('/{id}', [EmploymentContractController::class, 'update'])->permission(Permission::PROFILE_CONTRACT_WORK_UPDATE());
    Route::delete('/{id}', [EmploymentContractController::class, 'delete'])->permission(Permission::PROFILE_CONTRACT_WORK_UPDATE());
});
