<?php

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
 *   project:PROJECT_SAFETY.UPDATE      the user's role in the project, see ProjectRoleAccess
 *   project:PROJECT_SAFETY.VIEW@task   the same, in the project of a record, see AccessRecords
 *   project:PROJECT_ROLE.VIEW@project  the project that the request names; without one, no
 *   people@task             takes part in the record: created it, is assigned to it, or approves a step of it
 *   people@any-project      is in the team of a project, whichever it is
 *   approver@notification   is asked to approve a step of the record
 *   files                   deleting a file: a permission on the screen that its record is edited in
 */
return [
    // False lets everyone who is signed in through, as before the rules. For an emergency.
    'enforced' => (bool) env('API_ACCESS_ENFORCED', true),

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
];
