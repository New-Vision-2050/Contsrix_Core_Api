<?php

// Who may call each route that has no ->permission() of its own. The words: config/api_access.php.
return [
    'POST auths/alternative-step-login' => 'public',
    'POST auths/change-email' => 'public',
    'POST auths/check-answers-questions' => 'public',
    'POST auths/forget-password' => 'public',
    'GET auths/get-data-for-login-as-admin' => 'COMPANY_UPDATE',
    'POST auths/get-login-ways' => 'public',
    'POST auths/login' => 'public',
    'POST auths/login-as-admin' => 'public',
    'POST auths/login-otp' => 'public',
    'POST auths/login-step' => 'public',
    'POST auths/logout' => 'self',
    'POST auths/refresh-token' => 'self',
    'POST auths/resend-otp' => 'public',
    'POST auths/reset-password' => 'public',
    'POST auths/validate-reset-password-otp' => 'public',
];
