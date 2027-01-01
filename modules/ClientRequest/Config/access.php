<?php

// Who may call each route that has no ->permission() of its own. The words: config/api_access.php.
return [
    'GET client-requests/client-request-receiver-from' => 'public',
    'GET client-requests/client-request-services' => 'public',
    'GET client-requests/client-request-types' => 'public',
];
