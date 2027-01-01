<?php

// Who may call each route that has no ->permission() of its own. The words: config/api_access.php.
return [
    'GET job_titles' => [
        'ORGANIZATION_JOB_TITLE_LIST',
        'ORGANIZATION_JOB_TITLE_VIEW',
        'ORGANIZATION_JOB_TITLE_CREATE',
        'ORGANIZATION_JOB_TITLE_UPDATE',
        'ORGANIZATION_JOB_TITLE_DELETE',
        'ORGANIZATION_JOB_TITLE_ACTIVATE',
        'ORGANIZATION_JOB_TITLE_EXPORT',
    ],
    'GET job_titles/list' => 'names',
];
