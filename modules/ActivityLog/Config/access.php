<?php

// Who may call each route that has no ->permission() of its own. The words: config/api_access.php.
return [
    'GET activity_logs' => 'closed',
    'POST activity_logs' => 'closed',
    'GET activity_logs/{id}' => 'closed',
    'PUT activity_logs/{id}' => 'closed',
    'DELETE activity_logs/{id}' => 'closed',
];
