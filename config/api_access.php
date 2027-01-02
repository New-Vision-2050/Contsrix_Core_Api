<?php

use Modules\Company\CompanyCore\Models\Company;
use Modules\Company\CompanyCore\Models\CompanyLegalData;
use Modules\Company\CompanyCore\Models\CompanyOfficialDocument;
use Modules\CompanyUser\Models\CompanyUser;
use Modules\User\Models\User;
use Modules\UserInfo\EmploymentContract\Models\EmploymentContract;
use Modules\UserInfo\JobOffer\Models\JobOffer;
use Modules\UserInfo\ProfessionalCertificate\Models\ProfessionalCertificate;
use Modules\UserInfo\Qualification\Models\Qualification;
use Modules\UserInfo\UserEducationalCourse\Models\UserEducationalCourse;

/**
 * Who may call an API that has no `->permission()` of its own. Full guide: docs/PERMISSIONS.md.
 *
 * Every module lists its routes in Config/access.php, and a signed-in API route that is in neither place is refused.
 * A rule is one of these, or a list of them: the first that fits lets the request in.
 *
 *   self                    answers only about the person who is signed in, or lets them do something for themselves
 *   names                   reads a list of plain names that says nothing about the company (countries, banks)
 *   checked                 the code behind the route checks the record itself (forum members, the approver of a step)
 *   public                  no sign-in at all (the company's website, signing in)
 *   closed                  only a super admin; no screen uses it
 *   own:id                  the user in that route parameter or field is the one who is signed in
 *   PERMISSION_KEY          a key of Config/permissions.php
 *   group:employees         any permission of the programs listed under `groups`
 *   section:client.CREATE   the permissions of the tables made in the program settings; `section:any.LIST` for all of them
 *   section:form.LIST       the same, of the table whose registration form the request names
 *   section:role.CREATE     of the role (employee, client, broker) that the request names, in the caller's own company
 *   section:user.VIEW       of the tables that the person in the address is in
 *   project:PROJECT_SAFETY.UPDATE      the user's role in the project that the request names, see ProjectRoleAccess. None: no
 *   project:PROJECT_SAFETY.VIEW@task   the same, in the project of a record, see AccessRecords
 *   project:PROJECT_ARCHIVE.VIEW@archive  in the project that is named and the one of the folder
 *   project:PROJECT_ROLE.VIEW@any      in one project at least, for lists that are the same in all of them
 *   contract:VIEW           the screens of a contract, which name it instead of a project
 *   people@task             takes part in the record: created it, is assigned to it, or approves a step of it
 *   people@any-project      is in the team of a project, whichever it is
 *   client-company:client   the request makes the company of a new client (or broker), and the user may create clients
 *   approver@notification   is asked to approve a step of the record
 *   files                   deleting a file: the permission of the section that it is uploaded in, see `files` below
 */
return [
    // False lets everyone who is signed in through, as before the rules, except on the routes below. For an emergency.
    // Records of other companies stay closed: that check has its own switch, in config/company_records.php.
    'enforced' => (bool) env('API_ACCESS_ENFORCED', true),

    // While a check is off, write down who it would refuse. `php artisan permissions:refusals` counts them.
    'watch' => (bool) env('API_ACCESS_WATCH', true),

    // These asked for a permission of their own before they got a rule, or did not exist: the switch does not open them
    'always_enforced' => [
        'GET advance-requests/{id}',
        'GET companies/company-profile/company-branches',
        'GET company-users/show-identity-data/{id?}',
        'GET leave-requests/{id}',
        'GET projects/notifications/site-status-types',
        'GET projects/notifications/site-status-types/with-keys',
        'GET users/admin-users',
        'GET users/{id}',
        'DELETE projects/{project}/order-permits/{id}',
        'POST company-users/brokers/export',
        'POST company-users/clients/export',
    ],

    // Asked for this permission before, and for others now. While the switch is off, the old one is what counts.
    // Everything that changes something has to be here: see ApiAccessRulesTest
    'until_enforced' => [
        'GET companies' => 'COMPANY_LIST',
        'GET companies/brokers' => 'COMPANY_LIST',
        'GET companies/clients' => 'COMPANY_LIST',
        'GET job_types/export' => 'ORGANIZATION_JOB_TYPE_VIEW',
        'POST company-users/identity-data/{id?}' => 'USER_PROFILE_IDENTITY_UPDATE',
        'PATCH ecommerce/dashboard/orders/bulk-status' => 'ECOMMERCE_ORDER_UPDATE_STATUS',
        'PATCH ecommerce/dashboard/orders/{id}/status' => 'ECOMMERCE_ORDER_UPDATE_STATUS',
        'POST management_hierarchies/make-branch-main/{id}' => 'ORGANIZATION_BRANCH_UPDATE',
        'POST management_hierarchies/update-branch/{id}' => 'ORGANIZATION_BRANCH_UPDATE',
        'POST management_hierarchies/user-access/assign-users' => 'ORGANIZATION_BRANCH_UPDATE',
        'POST projects/notifications' => 'PROJECT_NOTIFICATION_CREATE',
        'POST projects/notifications/site-status-types' => 'PROJECT_NOTIFICATION_CREATE',
        'DELETE projects/notifications/site-status-types/{id}' => 'PROJECT_NOTIFICATION_DELETE',
        'PUT projects/notifications/site-status-types/{id}' => 'PROJECT_NOTIFICATION_UPDATE',
        'POST projects/notifications/site-status-types/{id}/keys' => 'PROJECT_NOTIFICATION_CREATE',
        'DELETE projects/notifications/site-status-types/{id}/keys/{key_id}' => 'PROJECT_NOTIFICATION_DELETE',
        'PUT projects/notifications/site-status-types/{id}/keys/{key_id}' => 'PROJECT_NOTIFICATION_UPDATE',
        'DELETE projects/notifications/{id}' => 'PROJECT_NOTIFICATION_DELETE',
        'POST projects/{id}/stamp' => 'PROJECT_MANAGEMENT_CREATE',
        'POST reports/{id}/regenerate' => 'REPORT_REGENERATE',
        'PATCH role_and_permissions/permissions/{id}/status' => 'PERMISSION_UPDATE',
        'PATCH role_and_permissions/roles/{id}/status' => 'ROLE_UPDATE',
        'DELETE user_professional_data/{id}' => 'PROFILE_CONTRACT_WORK_VIEW',
        'PUT user_professional_data/{id}' => 'PROFILE_CONTRACT_WORK_VIEW',
    ],

    // Programs that are about all the companies. Their permissions count in the central company only, whoever holds them
    'central_only' => [
        'companies.companies-list.*',
        'permissions.program-and-packages.*',
    ],

    /*
     * Lists that fill the pickers of many screens. Anyone with a permission in a program that has such a picker needs
     * the list, and nobody else does.
     *
     * "work-panel.*" is every permission of the main program, "human-resources.attendance.*" of the sub program.
     */
    'groups' => [
        // Names of employees
        'employees' => [
            'human-resources.*',
            'work-panel.*',
            'client-relations.*',
            'employee-task.*',
            'archive-library.*',
            'settings.company-profile.*',
            'settings.log.*',
            'program-management.users.*',
            'users.*',
        ],
        // Branches, managements and departments: one table, management_hierarchies, and one rule
        'structure' => [
            'human-resources.*',
            'work-panel.*',
            'client-relations.*',
            'employee-task.*',
            'archive-library.*',
            'companies.*',
            'settings.company-profile.*',
            'program-management.users.*',
            'users.*',
            'PROFILE_EMPLOYMENT_INFO_VIEW',
            'PROFILE_EMPLOYMENT_INFO_UPDATE',
        ],
        // Names of clients and brokers
        'clients' => [
            'client-relations.*',
            'work-panel.*',
            'ecommerce.*',
            'companies.*',
            'program-management.users.*',
            'users.*',
        ],
        // The screens that build approval steps
        'procedures' => [
            'HR_PROCEDURE_SETTING_VIEW',
            'HR_PROCEDURE_SETTING_UPDATE',
            'CLIENT_PROCEDURE_SETTING_VIEW',
            'CLIENT_PROCEDURE_SETTING_UPDATE',
            'TASK_DISTRIBUTION_SETTING_VIEW',
            'TASK_DISTRIBUTION_SETTING_UPDATE',
        ],
        'procedures-update' => [
            'HR_PROCEDURE_SETTING_UPDATE',
            'CLIENT_PROCEDURE_SETTING_UPDATE',
            'TASK_DISTRIBUTION_SETTING_UPDATE',
        ],
        // The profile screens, for somebody else's profile
        'profiles' => [
            'settings.user-profile.*',
            'USER_VIEW',
        ],
        // Any change to somebody's profile, and to the company's own
        'profiles-update' => [
            'USER_PROFILE_CONTACT_UPDATE',
            'USER_PROFILE_IDENTITY_UPDATE',
            'PROFILE_PERSONAL_INFO_UPDATE',
            'PROFILE_CONTACT_INFO_UPDATE',
            'PROFILE_PASSPORT_INFO_UPDATE',
            'PROFILE_BANK_INFO_UPDATE',
            'PROFILE_BANK_INFO_DELETE',
            'PROFILE_EXPERIENCE_UPDATE',
            'PROFILE_EXPERIENCE_DELETE',
            'PROFILE_COURSES_UPDATE',
            'PROFILE_COURSES_DELETE',
            'PROFILE_WORK_LICENSE_UPDATE',
            'PROFILE_ADDRESS_INFO_UPDATE',
            'PROFILE_MARITAL_STATUS_UPDATE',
            'PROFILE_MARITAL_STATUS_DELETE',
            'PROFILE_SOCIAL_MEDIA_UPDATE',
            'PROFILE_BORDER_NUMBER_UPDATE',
            'PROFILE_RESIDENCE_INFO_UPDATE',
            'PROFILE_ABOUT_ME_UPDATE',
            'PROFILE_CV_UPDATE',
            'PROFILE_JOB_OFFER_UPDATE',
            'PROFILE_CONTRACT_WORK_UPDATE',
            'PROFILE_EMPLOYMENT_INFO_UPDATE',
            'PROFILE_SALARY_INFO_UPDATE',
            'PROFILE_QUALIFICATION_UPDATE',
            'PROFILE_QUALIFICATION_DELETE',
            'PROFILE_CERTIFICATES_UPDATE',
            'PROFILE_CERTIFICATES_DELETE',
            'PROFILE_PRIVILEGES_UPDATE',
            'PROFILE_PRIVILEGES_DELETE',
            'USER_UPDATE',
        ],
        'company-profile-update' => [
            'COMPANY_PROFILE_OFFICIAL_DATA_UPDATE',
            'COMPANY_PROFILE_LEGAL_DATA_UPDATE',
            'COMPANY_PROFILE_LEGAL_DATA_DELETE',
            'COMPANY_PROFILE_ADDRESS_UPDATE',
            'COMPANY_PROFILE_BRANCH_UPDATE',
            'COMPANY_PROFILE_OFFICIAL_DOCUMENT_UPDATE',
            'COMPANY_PROFILE_OFFICIAL_DOCUMENT_DELETE',
            'COMPANY_UPDATE',
        ],
        // Creating a person: an employee, a client, a broker, or the manager of a new company
        'people-create' => [
            'USER_CREATE',
            'COMPANY_CREATE',
            'CLIENT_REQUEST_CREATE',
            'CLIENT_REQUEST_UPDATE',
        ],
        // The lists that the projects screens are filled with
        'projects' => [
            'work-panel.*',
        ],
        // The tables made in the program settings
        'sections' => [
            'SUB_ENTITY_LIST',
            'SUB_ENTITY_CREATE',
            'SUB_ENTITY_UPDATE',
            'SUB_ENTITY_DELETE',
            'SUB_ENTITY_ACTIVATE',
            'SUB_ENTITY_EXPORT',
            'SUPER_ENTITY_LIST',
            'SUPER_ENTITY_VIEW',
        ],
    ],

    /*
     * Who may delete a file, besides the person whose own paper it is: a permission to edit the section that it is uploaded
     * in, by the model it hangs on and its media collection ("*" for the rest). A file of any other model is refused.
     */
    'files' => [
        CompanyUser::class => [
            'upload_user' => ['PROFILE_PERSONAL_INFO_UPDATE'],
            'upload_biography' => ['PROFILE_CV_UPDATE'],
            'file_passport' => ['PROFILE_PASSPORT_INFO_UPDATE', 'USER_PROFILE_IDENTITY_UPDATE'],
            'file_identity' => ['USER_PROFILE_IDENTITY_UPDATE'],
            'file_border_number' => ['PROFILE_BORDER_NUMBER_UPDATE', 'USER_PROFILE_IDENTITY_UPDATE'],
            'file_entry_number' => ['PROFILE_RESIDENCE_INFO_UPDATE', 'USER_PROFILE_IDENTITY_UPDATE'],
            'file_work_permit' => ['PROFILE_WORK_LICENSE_UPDATE', 'USER_PROFILE_IDENTITY_UPDATE'],
            'file_industrial_safety' => ['USER_PROFILE_IDENTITY_UPDATE'],
        ],
        User::class => [
            'upload_user' => ['PROFILE_PERSONAL_INFO_UPDATE'],
            'upload_biography' => ['PROFILE_CV_UPDATE'],
        ],
        EmploymentContract::class => ['*' => ['PROFILE_CONTRACT_WORK_UPDATE']],
        JobOffer::class => ['*' => ['PROFILE_JOB_OFFER_UPDATE']],
        Qualification::class => ['*' => ['PROFILE_QUALIFICATION_UPDATE', 'PROFILE_QUALIFICATION_DELETE']],
        ProfessionalCertificate::class => ['*' => ['PROFILE_CERTIFICATES_UPDATE', 'PROFILE_CERTIFICATES_DELETE']],
        UserEducationalCourse::class => ['*' => ['PROFILE_COURSES_UPDATE', 'PROFILE_COURSES_DELETE']],
        Company::class => ['*' => ['COMPANY_PROFILE_OFFICIAL_DATA_UPDATE', 'COMPANY_UPDATE']],
        CompanyLegalData::class => ['*' => ['COMPANY_PROFILE_LEGAL_DATA_UPDATE', 'COMPANY_PROFILE_LEGAL_DATA_DELETE']],
        CompanyOfficialDocument::class => ['*' => ['COMPANY_PROFILE_OFFICIAL_DOCUMENT_UPDATE', 'COMPANY_PROFILE_OFFICIAL_DOCUMENT_DELETE']],
    ],
];
