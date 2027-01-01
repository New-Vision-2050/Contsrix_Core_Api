<?php

// Who may call each route that has no ->permission() of its own. The words: config/api_access.php.
return [
    'GET sub_entities/list/selection' => ['group:sections', 'section:any.LIST', 'section:any.VIEW', 'USER_LIST'],
    'PATCH sub_entities/records/attendance-status' => ['section:employee.ACTIVATE', 'section:employee.UPDATE', 'SUB_ENTITY_UPDATE', 'USER_UPDATE'],
    'GET sub_entities/records/list' => ['group:sections', 'section:form.LIST', 'section:form.VIEW', 'USER_LIST'],
    'POST sub_entities/records/list/export' => ['section:form.EXPORT', 'SUB_ENTITY_EXPORT'],
    'GET sub_entities/records/widgets' => ['group:sections', 'section:form.LIST', 'section:form.VIEW', 'USER_LIST'],
    'GET sub_entities/registration_forms/selection/list' => ['group:sections', 'section:any.LIST', 'section:any.VIEW', 'USER_LIST'],
    'POST sub_entities/slug-validate' => ['SUB_ENTITY_CREATE', 'SUB_ENTITY_UPDATE'],
    'GET sub_entities/super_entities/attributes/all' => ['group:sections', 'section:any.LIST', 'section:any.VIEW', 'USER_LIST'],
    'GET sub_entities/super_entities/attributes/config' => ['group:sections', 'section:any.LIST', 'section:any.VIEW', 'USER_LIST'],
    'POST sub_entities/super_entities/attributes/config/{id}' => 'SUB_ENTITY_UPDATE',
    'GET sub_entities/super_entities/default_attributes' => ['group:sections', 'section:any.LIST', 'section:any.VIEW', 'USER_LIST'],
    'GET sub_entities/super_entities/optional_attributes' => ['group:sections', 'section:any.LIST', 'section:any.VIEW', 'USER_LIST'],
    'POST sub_entities/super_entities/registration/config' => 'SUB_ENTITY_UPDATE',
    'GET sub_entities/super_entities/registration_forms' => ['group:sections', 'section:any.LIST', 'section:any.VIEW', 'USER_LIST'],
    'GET sub_entities/super_entity/sub_tables' => ['group:sections', 'section:any.LIST', 'section:any.VIEW', 'USER_LIST'],
    'GET sub_entities/{id}' => ['group:sections', 'section:any.LIST', 'section:any.VIEW', 'USER_LIST'],
    'GET sub_entities/{id}/show/attributes' => ['group:sections', 'section:any.LIST', 'section:any.VIEW', 'USER_LIST'],
    'PUT sub_entities/{id}/update/attributes' => 'SUB_ENTITY_UPDATE',
];
