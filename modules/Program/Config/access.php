<?php

// Who may call each route that has no ->permission() of its own. The words: config/api_access.php.
return [
    'GET programs' => ['group:sections', 'USER_LIST', 'ROLE_CREATE', 'ROLE_UPDATE'],
    'POST programs' => 'closed',
    // The names of the screens, for the sidebar and the path on top of every page.
    'GET programs/sub_entities/list' => 'names',
    'GET programs/sub_entities/select/list' => ['group:sections', 'USER_LIST', 'ROLE_CREATE', 'ROLE_UPDATE'],
    'GET programs/{id}' => ['group:sections', 'USER_LIST', 'ROLE_CREATE', 'ROLE_UPDATE'],
    'PUT programs/{id}' => 'closed',
    'DELETE programs/{id}' => 'closed',
];
