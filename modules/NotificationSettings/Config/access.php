<?php

// Who may call each route that has no ->permission() of its own. The words: config/api_access.php.
return [
    'GET notification_settings' => [
        'COMPANY_PROFILE_OFFICIAL_DOCUMENT_VIEW',
        'COMPANY_PROFILE_OFFICIAL_DOCUMENT_CREATE',
        'COMPANY_PROFILE_OFFICIAL_DOCUMENT_UPDATE',
    ],
    'PUT notification_settings' => ['COMPANY_PROFILE_OFFICIAL_DOCUMENT_CREATE', 'COMPANY_PROFILE_OFFICIAL_DOCUMENT_UPDATE'],
    'DELETE notification_settings/{id}' => 'COMPANY_PROFILE_OFFICIAL_DOCUMENT_DELETE',
];
