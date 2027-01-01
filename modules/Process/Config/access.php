<?php

// Who may call each route that has no ->permission() of its own. The words: config/api_access.php.
return [
    'GET processes' => 'closed',
    'POST processes' => 'closed',
    'POST processes/export' => 'closed',
    'GET processes/{id}' => 'closed',
    'PUT processes/{id}' => 'closed',
    'DELETE processes/{id}' => 'closed',
];
