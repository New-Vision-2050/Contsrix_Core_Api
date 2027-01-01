<?php

declare(strict_types=1);

namespace Modules\Project\ProjectManagement\Services;

use Illuminate\Support\Str;

/**
 * Arabic and English names of the permissions inside a project, for the role dialog.
 */
class ProjectPermissionLabels
{
    private const ACTIONS = [
        'view' => ['ar' => 'عرض', 'en' => 'View'],
        'list' => ['ar' => 'عرض قائمة', 'en' => 'List'],
        'create' => ['ar' => 'إضافة', 'en' => 'Create'],
        'update' => ['ar' => 'تعديل', 'en' => 'Update'],
        'delete' => ['ar' => 'حذف', 'en' => 'Delete'],
        'export' => ['ar' => 'تصدير', 'en' => 'Export'],
        'approve' => ['ar' => 'اعتماد', 'en' => 'Approve'],
        'reject' => ['ar' => 'رفض', 'en' => 'Reject'],
    ];

    /** The names match the tabs of the project screen. */
    private const SECTIONS = [
        'employee' => ['ar' => 'الكادر', 'en' => 'Cadre'],
        'archive-library' => ['ar' => 'المرفقات', 'en' => 'Attachments'],
        'archive-cycle' => ['ar' => 'دورة الوثائق', 'en' => 'Document Cycle'],
        'role' => ['ar' => 'الأدوار والصلاحيات', 'en' => 'Roles and Permissions'],
        'project-share' => ['ar' => 'الجهات المشاركة', 'en' => 'Shared Entities'],
        'notifications' => ['ar' => 'إشعارات الصيانة والطوارئ', 'en' => 'Maintenance and Emergency Notifications'],
        'site-status-type' => ['ar' => 'أنواع حالة الموقع', 'en' => 'Site Status Types'],
        'contractor' => ['ar' => 'المقاولين', 'en' => 'Contractors'],
        'work-order' => ['ar' => 'أوامر العمل', 'en' => 'Work Orders'],
        'safety' => ['ar' => 'السلامة', 'en' => 'Safety'],
    ];

    public static function section(string $section, string $locale): string
    {
        return self::SECTIONS[$section][$locale] ?? Str::headline($section);
    }

    public static function title(string $section, string $action, string $locale): string
    {
        return (self::ACTIONS[$action][$locale] ?? Str::headline($action)).' '.self::section($section, $locale);
    }

    /**
     * The `project_permissions` row of a permission name such as project-management.project-management*role.view.
     *
     * @return array{submodule: string, action: string, title: array{ar: string, en: string}, description: string, is_active: bool}
     */
    public static function row(string $name): array
    {
        [, $feature, $action] = explode('.', $name);
        $section = Str::after($feature, '*');

        return [
            'submodule' => $section,
            'action' => $action,
            'title' => ['ar' => self::title($section, $action, 'ar'), 'en' => self::title($section, $action, 'en')],
            'description' => self::title($section, $action, 'en').' in project',
            'is_active' => true,
        ];
    }
}
