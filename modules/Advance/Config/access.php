<?php

// Who may call each route that has no ->permission() of its own. The words: config/api_access.php.
return [
    'GET admin/advance-requests/inbox' => 'checked',
    'GET admin/advance-requests/inbox-counts' => 'checked',
    'PATCH admin/advance-requests/{id}/approve' => 'checked',
    'PATCH admin/advance-requests/{id}/reject' => 'checked',
    'POST advance-requests' => 'self',
    'GET advance-requests/my' => 'self',
    'GET advance-requests/{id}' => ['people@advance', 'ADVANCE_REQUEST_VIEW'],
    'POST advance-requests/{id}/approve' => 'checked',
    'POST advance-requests/{id}/cancel' => 'self',
    'POST advance-requests/{id}/reject' => 'checked',
    'GET my/advance-policies' => 'self',
];
