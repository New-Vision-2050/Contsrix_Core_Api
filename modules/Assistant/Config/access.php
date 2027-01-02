<?php

// Who may call each route that has no ->permission() of its own. The words: config/api_access.php.
return [
    'POST assistant/actions/{id}/cancel' => 'self',
    'POST assistant/actions/{id}/confirm' => 'self',
    'GET assistant/conversations' => 'self',
    'GET assistant/conversations/{id}' => 'self',
    'DELETE assistant/conversations/{id}' => 'self',
    'POST assistant/messages' => 'self',
    'GET assistant/prompt' => 'public',
    'GET assistant/status' => 'self',
    'GET assistant/turn' => 'public',
    'POST assistant/turn/files/fill' => 'public',
    'POST assistant/turn/files/read' => 'public',
    'GET assistant/turn/files/{file}' => 'public',
    'POST assistant/turn/finish' => 'public',
    'POST assistant/turn/tools/{tool}' => 'public',
    'POST assistant/turn/understood' => 'public',
];
