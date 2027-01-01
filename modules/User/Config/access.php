<?php

// Who may call each route that has no ->permission() of its own. The words: config/api_access.php.
return [
    'GET users' => ['group:employees', 'group:structure'],
    'GET users/available-tenants-for-auth-user' => 'self',
    'POST users/available-tenants-for-user' => 'public',
    'POST users/change-role-status' => ['USER_UPDATE', 'section:role.ACTIVATE'],
    'POST users/companies-by-email' => 'public',
    'GET users/info-alert' => ['own:user_id', 'HUMAN_RESOURCES_PROCEDURES_VIEW', 'group:profiles'],
    'GET users/me' => 'self',
    'GET users/my-permissions' => 'self',
    'GET users/my-roles' => 'self',
    'GET users/names' => 'LOG_LIST',
    'POST users/send-email-company-link' => [
        'group:people-create',
        'section:any.CREATE',
        'COMPANY_VIEW',
        'COMPANY_UPDATE',
        'section:any.UPDATE',
        'USER_UPDATE',
    ],
    'POST users/test-notification' => 'closed',
    'POST users/test-silent-notification' => 'closed',
    'POST users/update-fcm-token' => 'self',
    // The forms of the employees, clients and brokers tables open with it
    'GET users/{id}' => ['USER_VIEW', 'USER_UPDATE', 'section:user.VIEW', 'section:user.UPDATE'],
    'GET users/{id}/audits' => ['own:id', 'LOG_LIST', 'group:profiles'],
];
