<?php

return [
    'permissions' => [
        // ================================================================================================
        // WEBSITE CMS MODULE PERMISSIONS
        // Website Content Management System
        // ================================================================================================

        // Website About Us Management
        'WEBSITE_ABOUT_US_VIEW' => 'website-cms.website-about-us*website-about-us.view',
        'WEBSITE_ABOUT_US_UPDATE' => 'website-cms.website-about-us*website-about-us.update',


        // Website Address Management
        'WEBSITE_ADDRESS_LIST' => 'website-cms.website-contact-info*website-address.list',
        'WEBSITE_ADDRESS_CREATE' => 'website-cms.website-contact-info*website-address.create',
        'WEBSITE_ADDRESS_UPDATE' => 'website-cms.website-contact-info*website-address.update',
        'WEBSITE_ADDRESS_DELETE' => 'website-cms.website-contact-info*website-address.delete',

        // Website Contact Info Management
        'WEBSITE_CONTACT_INFO_VIEW' => 'website-cms.website-contact-info*website-contact-info.view',
        'WEBSITE_CONTACT_INFO_UPDATE' => 'website-cms.website-contact-info*website-contact-info.update',

        // Category Website CMS Management
        'CATEGORY_WEBSITE_CMS_LIST' => 'website-cms.category-website-cms*category-website-cms.list',
        'CATEGORY_WEBSITE_CMS_CREATE' => 'website-cms.category-website-cms*category-website-cms.create',
        'CATEGORY_WEBSITE_CMS_UPDATE' => 'website-cms.category-website-cms*category-website-cms.update',
        'CATEGORY_WEBSITE_CMS_DELETE' => 'website-cms.category-website-cms*category-website-cms.delete',

        // Founder Management
        'FOUNDER_LIST' => 'website-cms.founder*founder.list',
        'FOUNDER_CREATE' => 'website-cms.founder*founder.create',
        'FOUNDER_UPDATE' => 'website-cms.founder*founder.update',
        'FOUNDER_DELETE' => 'website-cms.founder*founder.delete',
        'FOUNDER_EXPORT' => 'website-cms.founder*founder.export',

        // Social Media Link Management
        'SOCIAL_MEDIA_LINK_LIST' => 'website-cms.website-contact-info*social-media-link.list',
        'SOCIAL_MEDIA_LINK_CREATE' => 'website-cms.website-contact-info*social-media-link.create',
        'SOCIAL_MEDIA_LINK_UPDATE' => 'website-cms.website-contact-info*social-media-link.update',
        'SOCIAL_MEDIA_LINK_ACTIVATE' => 'website-cms.website-contact-info*social-media-link.activate',
        'SOCIAL_MEDIA_LINK_DELETE' => 'website-cms.website-contact-info*social-media-link.delete',

        // Website Home Page Setting Management
        'WEBSITE_HOME_PAGE_SETTING_VIEW' => 'website-cms.website-home-page-setting*website-home-page-setting.view',
        'WEBSITE_HOME_PAGE_SETTING_UPDATE' => 'website-cms.website-home-page-setting*website-home-page-setting.update',

        // Website Theme Setting Management
        'WEBSITE_THEME_VIEW' => 'website-cms.website-theme*website-theme.view',
        'WEBSITE_THEME_UPDATE' => 'website-cms.website-theme*website-theme.update',

        // Website Icon Management
        'WEBSITE_ICON_LIST' => 'website-cms.website-icon*website-icon.list',
        'WEBSITE_ICON_CREATE' => 'website-cms.website-icon*website-icon.create',
        'WEBSITE_ICON_UPDATE' => 'website-cms.website-icon*website-icon.update',
        'WEBSITE_ICON_DELETE' => 'website-cms.website-icon*website-icon.delete',

        // Website News Management
        'WEBSITE_NEWS_LIST' => 'website-cms.website-news*website-news.list',
        'WEBSITE_NEWS_CREATE' => 'website-cms.website-news*website-news.create',
        'WEBSITE_NEWS_UPDATE' => 'website-cms.website-news*website-news.update',
        'WEBSITE_NEWS_DELETE' => 'website-cms.website-news*website-news.delete',
        'WEBSITE_NEWS_EXPORT' => 'website-cms.website-news*website-news.export',

        // Website Our Service Management
        'WEBSITE_OUR_SERVICE_VIEW' => 'website-cms.website-our-service*website-our-service.view',
        'WEBSITE_OUR_SERVICE_UPDATE' => 'website-cms.website-our-service*website-our-service.update',

        // Website Project Management
        'WEBSITE_PROJECT_LIST' => 'website-cms.website-project-setting*website-project.list',
        'WEBSITE_PROJECT_CREATE' => 'website-cms.website-project-setting*website-project.create',
        'WEBSITE_PROJECT_UPDATE' => 'website-cms.website-project-setting*website-project.update',
        'WEBSITE_PROJECT_DELETE' => 'website-cms.website-project-setting*website-project.delete',
        'WEBSITE_PROJECT_EXPORT' => 'website-cms.website-project-setting*website-project.export',

        // Website Project Setting Management
        'WEBSITE_PROJECT_SETTING_LIST' => 'website-cms.website-project-setting*website-project-setting.list',
        'WEBSITE_PROJECT_SETTING_CREATE' => 'website-cms.website-project-setting*website-project-setting.create',
        'WEBSITE_PROJECT_SETTING_UPDATE' => 'website-cms.website-project-setting*website-project-setting.update',
        'WEBSITE_PROJECT_SETTING_DELETE' => 'website-cms.website-project-setting*website-project-setting.delete',
        'WEBSITE_PROJECT_SETTING_EXPORT' => 'website-cms.website-project-setting*website-project-setting.export',

        // Website Service Management
        'WEBSITE_SERVICE_LIST' => 'website-cms.website-service*website-service.list',
        'WEBSITE_SERVICE_CREATE' => 'website-cms.website-service*website-service.create',
        'WEBSITE_SERVICE_UPDATE' => 'website-cms.website-service*website-service.update',
        'WEBSITE_SERVICE_ACTIVATE' => 'website-cms.website-service*website-service.activate',
        'WEBSITE_SERVICE_DELETE' => 'website-cms.website-service*website-service.delete',



        // Website Service Management
        'WEBSITE_THEME_SETTING_LIST' => 'website-cms.website-theme-setting*website-theme-setting.list',
        'WEBSITE_THEME_SETTING_VIEW' => 'website-cms.website-theme-setting*website-theme-setting.show',
        'WEBSITE_THEME_SETTING_ACTIVATE' => 'website-cms.website-theme-setting*website-theme-setting.activate',


        // Website Term And Condition Management
        'WEBSITE_TERM_AND_CONDITION_VIEW' => 'website-cms.website-term-and-condition*website-term-and-condition.view',
        'WEBSITE_TERM_AND_CONDITION_UPDATE' => 'website-cms.website-term-and-condition*website-term-and-condition.update',


        'WEBSITE_CONTACT_MESSAGE_LIST' => 'website-cms.website-contact-message*website-contact-message.list',
        'WEBSITE_CONTACT_MESSAGE_UPDATE' => 'website-cms.website-contact-message*website-contact-message.update',
        'WEBSITE_CONTACT_MESSAGE_DELETE' => 'website-cms.website-contact-message*website-contact-message.delete',
        'WEBSITE_CONTACT_MESSAGE_EXPORT' => 'website-cms.website-contact-message*website-contact-message.export',

    ]
];
