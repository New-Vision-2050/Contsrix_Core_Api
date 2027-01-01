<?php

// Who may call each route that has no ->permission() of its own. The words: config/api_access.php.
return [
    'GET stakeholders' => 'names',
    'POST stakeholders' => 'closed',
    'GET stakeholders/{id}' => 'names',
    'PUT stakeholders/{id}' => 'closed',
    'DELETE stakeholders/{id}' => 'closed',
];
