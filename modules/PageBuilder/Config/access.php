<?php

// Who may call each route that has no ->permission() of its own. The words: config/api_access.php.
return [
    'GET schema' => 'closed',
    'GET schema/{tableName}' => 'closed',
];
