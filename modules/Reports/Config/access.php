<?php

// Who may call each route that has no ->permission() of its own. The words: config/api_access.php.
return [
    'POST reports/employees-report' => ['REPORT_CREATE', 'project:PROJECT_EMPLOYEE.VIEW'],
    'GET reports/lookups' => [
        'REPORT_LIST',
        'REPORT_VIEW',
        'REPORT_CREATE',
        'REPORT_TEMPLATE_LIST',
        'REPORT_TEMPLATE_VIEW',
        'REPORT_TEMPLATE_CREATE',
        'REPORT_TEMPLATE_UPDATE',
    ],
];
