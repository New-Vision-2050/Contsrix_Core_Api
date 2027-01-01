<?php

// Who may call each route that has no ->permission() of its own. The words: config/api_access.php.
return [
    'GET audits' => ['own:user_id', 'LOG_LIST', 'HUMAN_RESOURCES_PROCEDURES_VIEW', 'group:profiles'],
    'GET audits/activity-log' => 'LOG_LIST',
    'GET audits/{id}' => 'LOG_LIST',
    'DELETE audits/{id}' => 'closed',
];
