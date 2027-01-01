<?php

// Who may call each route that has no ->permission() of its own. The words: config/api_access.php.
return [
    'GET units' => 'names',
    'POST units' => 'closed',
    'POST units/export' => 'closed',
    'GET units/{id}' => 'names',
    'PUT units/{id}' => 'closed',
    'DELETE units/{id}' => 'closed',
];
