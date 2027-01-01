<?php

// Who may call each route that has no ->permission() of its own. The words: config/api_access.php.
return [
    'GET procedure-settings' => ['group:procedures', 'project:PROJECT_ARCHIVE_CYCLE.VIEW@project'],
    'POST procedure-settings' => ['group:procedures-update', 'project:PROJECT_ARCHIVE_CYCLE.CREATE@project'],
    'GET procedure-settings/approval-responsibles' => 'self',
    'POST procedure-settings/export' => 'group:procedures-update',
    'GET procedure-settings/forms-conditions' => ['group:procedures', 'project:PROJECT_ARCHIVE_CYCLE.VIEW@any'],
    'GET procedure-settings/internal-procedures' => 'self',
    'POST procedure-settings/internal-procedures' => ['group:procedures-update', 'project:PROJECT_ARCHIVE_CYCLE.CREATE@project'],
    'GET procedure-settings/job-attributes' => ['group:procedures', 'project:PROJECT_ARCHIVE_CYCLE.VIEW@any'],
    'POST procedure-settings/reorder' => ['group:procedures-update', 'project:PROJECT_ARCHIVE_CYCLE.UPDATE@procedure'],
    'GET procedure-settings/types' => ['group:procedures', 'project:PROJECT_ARCHIVE_CYCLE.VIEW@any'],
    'POST procedure-settings/work_flows' => 'group:procedures-update',
    'GET procedure-settings/{id}' => ['group:procedures', 'project:PROJECT_ARCHIVE_CYCLE.VIEW@procedure'],
    'PUT procedure-settings/{id}' => ['group:procedures-update', 'project:PROJECT_ARCHIVE_CYCLE.UPDATE@procedure'],
    'DELETE procedure-settings/{id}' => ['group:procedures-update', 'project:PROJECT_ARCHIVE_CYCLE.UPDATE@procedure'],
    'GET procedure-settings/{id}/available-forms' => ['group:procedures', 'project:PROJECT_ARCHIVE_CYCLE.VIEW@procedure'],
    'GET procedure-settings/{id}/internal-procedures/by-form/{formKey}' => ['group:procedures', 'project:PROJECT_ARCHIVE_CYCLE.VIEW@procedure'],
    'POST procedure-settings/{id}/internal-procedures/{internalProcedureId}' => [
        'group:procedures-update',
        'project:PROJECT_ARCHIVE_CYCLE.UPDATE@procedure',
    ],
    'DELETE procedure-settings/{id}/internal-procedures/{internalProcedureId}' => [
        'group:procedures-update',
        'project:PROJECT_ARCHIVE_CYCLE.UPDATE@procedure',
    ],
    'PUT procedure-settings/{id}/internal-procedures/{internalProcedureId}/set-status' => [
        'group:procedures-update',
        'project:PROJECT_ARCHIVE_CYCLE.UPDATE@procedure',
    ],
    'GET procedure-settings/{procedureSettingId}/steps' => ['group:procedures', 'project:PROJECT_ARCHIVE_CYCLE.VIEW@procedure'],
    'POST procedure-settings/{procedureSettingId}/steps' => ['group:procedures-update', 'project:PROJECT_ARCHIVE_CYCLE.UPDATE@procedure'],
    'POST procedure-settings/{procedureSettingId}/steps/reorder' => ['group:procedures-update', 'project:PROJECT_ARCHIVE_CYCLE.UPDATE@procedure'],
    'GET procedure-settings/{procedureSettingId}/steps/{stepId}' => ['group:procedures', 'project:PROJECT_ARCHIVE_CYCLE.VIEW@procedure'],
    'POST procedure-settings/{procedureSettingId}/steps/{stepId}' => ['group:procedures-update', 'project:PROJECT_ARCHIVE_CYCLE.UPDATE@procedure'],
    'DELETE procedure-settings/{procedureSettingId}/steps/{stepId}' => ['group:procedures-update', 'project:PROJECT_ARCHIVE_CYCLE.UPDATE@procedure'],
];
