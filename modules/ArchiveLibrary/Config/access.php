<?php

// Who may call each route that has no ->permission() of its own. The words: config/api_access.php.
return [
    'GET files' => ['FOLDER_LIST', 'project:PROJECT_ARCHIVE.VIEW@archive'],
    'POST files' => ['FILE_CREATE', 'project:PROJECT_ARCHIVE.CREATE@archive'],
    'POST files/copy' => ['FILE_UPDATE', 'project:PROJECT_ARCHIVE.UPDATE@file-move'],
    'POST files/cut' => ['FILE_UPDATE', 'project:PROJECT_ARCHIVE.UPDATE@file-move'],
    'POST files/download' => ['FOLDER_LIST', 'project:PROJECT_ARCHIVE.VIEW@file', 'people@file'],
    'POST files/employee-archive/sync' => 'FOLDER_UPDATE',
    'POST files/export' => ['FILE_EXPORT', 'project:PROJECT_ARCHIVE.VIEW@file'],
    'POST files/favourites' => ['FOLDER_LIST', 'project:PROJECT_ARCHIVE.VIEW@file', 'people@file'],
    'DELETE files/favourites' => ['FOLDER_LIST', 'project:PROJECT_ARCHIVE.VIEW@file', 'people@file'],
    'GET files/favourites' => 'self',
    'POST files/share' => ['FILE_SHARE', 'project:PROJECT_ARCHIVE.UPDATE@file'],
    'GET files/widgets' => ['FOLDER_LIST', 'project:PROJECT_ARCHIVE.VIEW@archive'],
    'DELETE files/{id}' => ['FILE_DELETE', 'project:PROJECT_ARCHIVE.DELETE@file'],
    'POST files/{id}' => ['FILE_UPDATE', 'project:PROJECT_ARCHIVE.UPDATE@file'],
    'GET files/{id}' => ['FOLDER_LIST', 'project:PROJECT_ARCHIVE.VIEW@file', 'people@file'],
    'PUT files/{id}/change-status' => ['FILE_ACTIVATE', 'project:PROJECT_ARCHIVE.UPDATE@file'],
    'GET files/{id}/download' => ['FOLDER_LIST', 'project:PROJECT_ARCHIVE.VIEW@file', 'people@file'],
    'GET folders' => ['FOLDER_LIST', 'project:PROJECT_ARCHIVE.VIEW@archive'],
    'POST folders' => ['FOLDER_CREATE', 'project:PROJECT_ARCHIVE.CREATE@archive'],
    'GET folders/child-folders/{id}' => ['FOLDER_LIST', 'project:PROJECT_ARCHIVE.VIEW@folder'],
    'GET folders/contents' => ['FOLDER_LIST', 'project:PROJECT_ARCHIVE.VIEW@archive', 'contract:VIEW'],
    'POST folders/file' => ['FILE_CREATE', 'project:PROJECT_ARCHIVE.CREATE@folder'],
    'GET folders/get-all-folders' => ['FOLDER_LIST', 'FILE_UPDATE', 'project:PROJECT_ARCHIVE.VIEW@archive'],
];
