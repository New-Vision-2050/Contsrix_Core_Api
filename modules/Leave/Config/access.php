<?php

// Who may call each route that has no ->permission() of its own. The words: config/api_access.php.
return [
    'GET admin/leave-requests/inbox' => 'checked',
    'GET admin/leave-requests/inbox-counts' => 'checked',
    'PATCH admin/leave-requests/{id}/approve' => 'checked',
    'PATCH admin/leave-requests/{id}/reject' => 'checked',
    'POST leave-requests' => 'self',
    'GET leave-requests/my' => 'self',
    'GET leave-requests/{id}' => ['people@leave', 'LEAVE_REQUEST_VIEW'],
    'POST leave-requests/{id}/approve' => 'checked',
    'POST leave-requests/{id}/cancel' => 'self',
    'POST leave-requests/{id}/reject' => 'checked',
    'GET my/leave-policies' => 'self',
];
