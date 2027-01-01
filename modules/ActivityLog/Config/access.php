<?php

// Who may call each route that has no ->permission() of its own. The words: config/api_access.php.
return [
    'GET activity_logs' => 'LOG_LIST',
    'POST activity_logs' => 'closed',
    'GET activity_logs/{id}' => 'LOG_LIST',
    'PUT activity_logs/{id}' => 'closed',
    'DELETE activity_logs/{id}' => 'closed',
];
