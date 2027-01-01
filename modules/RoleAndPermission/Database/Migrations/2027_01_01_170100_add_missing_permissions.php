<?php

use Illuminate\Database\Migrations\Migration;
use Modules\RoleAndPermission\Services\PermissionRollout;

/**
 * Screens that had no permission of their own get one. Whoever could open the screen until now keeps it.
 */
return new class extends Migration
{
    public function up(): void
    {
        $programSettings = ['IDENTIFIER_LIST', 'LOGIN_WAY_LIST', 'DRIVER_VIEW'];
        // The HR settings page opens with any of these.
        $hrSettings = [
            'EMPLOYEE_ATTENDANCE_CONSTRAINTS_VIEW', 'EMPLOYEE_ATTENDANCE_CONSTRAINTS_CREATE',
            'EMPLOYEE_ATTENDANCE_CONSTRAINTS_UPDATE', 'EMPLOYEE_ATTENDANCE_CONSTRAINTS_DELETE',
        ];
        $clientSettings = ['CLIENT_SETTING_UPDATE'];

        app(PermissionRollout::class)->add([
            'ACADEMIC_DATA_CREATE' => $programSettings,
            'ACADEMIC_DATA_UPDATE' => $programSettings,
            'ACADEMIC_DATA_DELETE' => $programSettings,
            'IDENTIFIER_ACTIVATE' => ['IDENTIFIER_LIST'],
            'MEDICAL_INSURANCE_LIST' => $hrSettings,
            'MEDICAL_INSURANCE_CREATE' => $hrSettings,
            'MEDICAL_INSURANCE_UPDATE' => $hrSettings,
            'MEDICAL_INSURANCE_DELETE' => $hrSettings,
            'HR_PROCEDURE_SETTING_VIEW' => $hrSettings,
            'HR_PROCEDURE_SETTING_UPDATE' => $hrSettings,
            'CLIENT_PROCEDURE_SETTING_VIEW' => $clientSettings,
            'CLIENT_PROCEDURE_SETTING_UPDATE' => $clientSettings,
            'TASK_DISTRIBUTION_SETTING_VIEW' => ['PROJECT_TYPE_LIST'],
            'TASK_DISTRIBUTION_SETTING_UPDATE' => ['PROJECT_TYPE_LIST'],
            'ORGANIZATION_USERS_EXPORT' => ['ORGANIZATION_USERS_VIEW'],
            'ORGANIZATION_BRANCH_EXPORT' => ['ORGANIZATION_BRANCH_VIEW'],
            'ORGANIZATION_MANAGEMENT_EXPORT' => ['ORGANIZATION_MANAGEMENT_VIEW'],
            'FILE_SHARE' => ['FOLDER_LIST'],
            'WEBSITE_CONTACT_MESSAGE_EXPORT' => ['WEBSITE_CONTACT_MESSAGE_LIST'],
        ]);
    }

    public function down(): void
    {
        // The permissions may have been given to more roles since, so they stay.
    }
};
