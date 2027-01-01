<?php

// Who may call each route that has no ->permission() of its own. The words: config/api_access.php.
return [
    'GET countries' => 'names',
    'POST countries' => 'closed',
    'GET countries/cities' => 'names',
    'GET countries/currencies' => 'names',
    'GET countries/get-country-states-cities' => 'names',
    'GET countries/get-states-by-branch' => 'names',
    'POST countries/states' => 'closed',
    'GET countries/states/list' => 'names',
    'GET countries/states/{id}' => 'names',
    'PUT countries/states/{id}' => 'closed',
    'DELETE countries/states/{id}' => 'closed',
    'GET countries/{id}' => 'names',
    'PUT countries/{id}' => 'closed',
    'DELETE countries/{id}' => 'closed',
];
