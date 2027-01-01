<?php

// The same procedure screens open from three programs, each with its own permission.
return [
    'permissions' => [
        // Human resources
        'HR_PROCEDURE_SETTING_VIEW' => 'human-resources.settings*procedure-setting.view',
        'HR_PROCEDURE_SETTING_UPDATE' => 'human-resources.settings*procedure-setting.update',

        // Client relations
        'CLIENT_PROCEDURE_SETTING_VIEW' => 'client-relations.client-setting*procedure-setting.view',
        'CLIENT_PROCEDURE_SETTING_UPDATE' => 'client-relations.client-setting*procedure-setting.update',

        // Work panel
        'TASK_DISTRIBUTION_SETTING_VIEW' => 'work-panel.project-settings*task-distribution.view',
        'TASK_DISTRIBUTION_SETTING_UPDATE' => 'work-panel.project-settings*task-distribution.update',
    ],
];
