<?php

// Who may call each route that has no ->permission() of its own. The words: config/api_access.php.
return [
    'POST biographies' => 'PROFILE_CV_UPDATE',
    'GET biographies/user/{id}' => ['own:id', 'group:profiles'],
    'GET biographies/{id}' => 'group:profiles',
    'PUT biographies/{id}' => 'PROFILE_CV_UPDATE',
    'DELETE biographies/{id}' => 'PROFILE_CV_UPDATE',
    'GET contractual-relationship/types' => 'names',
    'GET contractual-relationship/{id}' => ['own:id', 'group:profiles'],
    'PUT contractual-relationship/{id}' => 'PROFILE_CONTRACT_WORK_UPDATE',
    'POST job_offers' => 'PROFILE_JOB_OFFER_UPDATE',
    'GET job_offers/user/{id}' => ['own:id', 'group:profiles'],
    'GET professional_certificates/professional-degrees' => 'names',
    'POST user_professional_data' => 'PROFILE_EMPLOYMENT_INFO_UPDATE',
    'GET user_professional_data/user/{id}' => ['own:id', 'group:profiles'],
    'POST user_statuses/activation/{id}' => ['USER_UPDATE', 'section:employee.UPDATE'],
    'POST user_statuses/password/{id}' => ['USER_UPDATE', 'section:employee.UPDATE'],
    'GET user_statuses/user/{id}' => ['own:id', 'group:profiles'],
];
