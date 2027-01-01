<?php

use Illuminate\Support\Facades\Route;
use Modules\Company\CompanyCore\Controllers\CompanyController;
use Modules\Company\CompanyCore\Controllers\CompanyProfileController;
use Modules\RoleAndPermission\Enums\Permission;
use Stancl\Tenancy\Middleware\InitializeTenancyByRequestData;

Route::get('/company-by-host', [CompanyController::class, 'getCompanyByHost'])->name('companies.company-by-host');
Route::get('/by-serial-number', [CompanyController::class, 'getBySerialNumber']);

Route::middleware(['auth:api'])->group(function () {
    Route::get('branches/user/{id}', [CompanyController::class, 'branches']);
    Route::get('managements/user/{id}', [CompanyController::class, 'managements']);
});

Route::middleware(['auth:api', InitializeTenancyByRequestData::class])->group(function () {
    Route::get('/', [CompanyController::class, 'index'])->name('companies.index')->permission(Permission::COMPANY_LIST());
    Route::get('/clients', [CompanyController::class, 'getClientCompanies'])->name('companies.clients')->permission(
        Permission::COMPANY_LIST(),
        Permission::PROJECT_MANAGEMENT_LIST(),
        Permission::PROJECT_MANAGEMENT_VIEW(),
        Permission::PROJECT_MANAGEMENT_CREATE(),
        Permission::PROJECT_MANAGEMENT_UPDATE(),
        Permission::CLIENT_REQUEST_LIST(),
        Permission::CLIENT_REQUEST_VIEW(),
        Permission::CLIENT_REQUEST_CREATE(),
        Permission::CLIENT_REQUEST_UPDATE(),
    );
    Route::get('/brokers', [CompanyController::class, 'getBrokerCompanies'])->name('companies.brokers')->permission(Permission::COMPANY_LIST(), Permission::CLIENT_REQUEST_LIST(), Permission::CLIENT_REQUEST_VIEW(), Permission::CLIENT_REQUEST_CREATE(), Permission::CLIENT_REQUEST_UPDATE());
    Route::get('/current-auth-company', [CompanyController::class, 'getCurrentCompanyLoggedIn'])->name('companies.current-auth-company');
    Route::post('/export', [CompanyController::class, 'export'])->name('companies.export')->permission(Permission::COMPANY_EXPORT());
    Route::get('/widget', [CompanyController::class, 'widget']);
    Route::post('/', [CompanyController::class, 'store'])->name('companies.store'); // TODO ->permission(Permission::COMPANY_CREATE(),Permission::CLIENT_CREATE());
    Route::post('/validated', [CompanyController::class, 'validated']);
    Route::post('/test', [CompanyController::class, 'test']);

    Route::put('/{id}/activate', [CompanyController::class, 'activate']);
    Route::put('/{id}/mark-as-client', [CompanyController::class, 'markAsClient']);
    Route::get('/{id}', [CompanyController::class, 'show'])->name('companies.show')->permission(Permission::COMPANY_VIEW());
    Route::put('/{id}', [CompanyController::class, 'update'])->permission(Permission::COMPANY_UPDATE());
    Route::delete('/delete-last', [CompanyController::class, 'deleteLastCreated'])->name('companies.delete')->permission(Permission::COMPANY_DELETE());
    Route::delete('/{id}', [CompanyController::class, 'delete'])->name('companies.delete')->permission(Permission::COMPANY_DELETE());

    Route::group(['prefix' => 'company-profile'], function () {
        Route::prefix('official-data')->group(function () {
            Route::put('/', [CompanyProfileController::class, 'updateOfficialData']); // ->permission(Permission::COMPANY_PROFILE_OFFICIAL_DATA_UPDATE());
            Route::post('/request', [CompanyProfileController::class, 'updateOfficialDataRequest']); // ->permission(Permission::COMPANY_PROFILE_OFFICIAL_DATA_UPDATE());
        });

        Route::prefix('official-document')->group(function () {
            Route::post('/', [CompanyProfileController::class, 'createOfficialDocument']); // ->permission(Permission::COMPANY_PROFILE_OFFICIAL_DOCUMENT_CREATE());
            Route::post('/update/{id}', [CompanyProfileController::class, 'updateOfficialDocument']); // ->permission(Permission::COMPANY_PROFILE_OFFICIAL_DOCUMENT_UPDATE());
            Route::delete('/media/{id}/{media_id}', [CompanyProfileController::class, 'deleteOfficialDocumentMedia']);
            Route::delete('/{id}', [CompanyProfileController::class, 'deleteOfficialDocument']); // ->permission(Permission::COMPANY_PROFILE_OFFICIAL_DOCUMENT_DELETE());
        });

        Route::prefix('legal-data')->group(function () {
            Route::post('/request', [CompanyProfileController::class, 'requestUpdateLegalDataRequest'])->permission(Permission::COMPANY_PROFILE_LEGAL_DATA_UPDATE());
            Route::post('/update', [CompanyProfileController::class, 'updateCompanyLegalData'])->permission(Permission::COMPANY_PROFILE_LEGAL_DATA_UPDATE());
            Route::post('/create-legal-data', [CompanyProfileController::class, 'createLegalData'])->permission(Permission::COMPANY_PROFILE_LEGAL_DATA_CREATE());
            Route::delete('/{id}', [CompanyProfileController::class, 'deleteLegalData'])->permission(Permission::COMPANY_PROFILE_LEGAL_DATA_DELETE());
        });

        Route::post('assign-logo', [CompanyProfileController::class, 'setCompanyLogo']);
        Route::post('validate-logo', [CompanyProfileController::class, 'validateCompanyLogo']);

        Route::prefix('national-address')->group(function () {
            Route::post('/', [CompanyProfileController::class, 'getAddressFromMap'])->permission(Permission::COMPANY_VIEW(), Permission::COMPANY_PROFILE_ADDRESS_VIEW(), Permission::COMPANY_PROFILE_BRANCH_VIEW());
            Route::put('/{id}', [CompanyProfileController::class, 'setAddress'])->permission(Permission::COMPANY_PROFILE_ADDRESS_UPDATE());
        });

        // Separated API endpoints for company data
        Route::get('company-legal-data', [CompanyProfileController::class, 'getCompanyLegalData'])->permission(Permission::COMPANY_VIEW(), Permission::COMPANY_PROFILE_LEGAL_DATA_VIEW(), Permission::COMPANY_PROFILE_BRANCH_VIEW());
        Route::get('company-address', [CompanyProfileController::class, 'getCompanyAddress'])->permission(Permission::COMPANY_VIEW(), Permission::COMPANY_PROFILE_ADDRESS_VIEW(), Permission::COMPANY_PROFILE_BRANCH_VIEW());
        Route::get('company-official-documents', [CompanyProfileController::class, 'getCompanyOfficialDocuments'])->permission(Permission::COMPANY_VIEW(), Permission::COMPANY_PROFILE_OFFICIAL_DOCUMENT_VIEW(), Permission::COMPANY_PROFILE_BRANCH_VIEW());
        Route::get('company-branches', [CompanyProfileController::class, 'getCompanyBranches'])->permission(
            Permission::COMPANY_VIEW(),
            Permission::COMPANY_PROFILE_BRANCH_LIST(),
            Permission::COMPANY_PROFILE_BRANCH_VIEW(),
            Permission::ORGANIZATION_BRANCH_VIEW(),
            Permission::ORGANIZATION_MANAGEMENT_VIEW(),
            Permission::ORGANIZATION_DEPARTMENT_VIEW(),
            Permission::ORGANIZATION_USERS_VIEW(),
            Permission::HUMAN_RESOURCES_PROCEDURES_VIEW(),
        );

    });
});
