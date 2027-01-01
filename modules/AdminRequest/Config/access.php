<?php

// Who may call each route that has no ->permission() of its own. The words: config/api_access.php.
return [
    'GET admin_requests' => [
        'COMPANY_PROFILE_OFFICIAL_DATA_VIEW',
        'COMPANY_PROFILE_OFFICIAL_DATA_UPDATE',
        'COMPANY_PROFILE_LEGAL_DATA_VIEW',
        'COMPANY_PROFILE_LEGAL_DATA_CREATE',
        'COMPANY_PROFILE_LEGAL_DATA_UPDATE',
        'COMPANY_UPDATE',
    ],
    'GET admin_requests/{id}' => [
        'COMPANY_PROFILE_OFFICIAL_DATA_VIEW',
        'COMPANY_PROFILE_OFFICIAL_DATA_UPDATE',
        'COMPANY_PROFILE_LEGAL_DATA_VIEW',
        'COMPANY_PROFILE_LEGAL_DATA_CREATE',
        'COMPANY_PROFILE_LEGAL_DATA_UPDATE',
        'COMPANY_UPDATE',
    ],
    'DELETE admin_requests/{id}' => 'closed',
    'POST admin_requests/{id}/take-action' => 'COMPANY_UPDATE',
];
