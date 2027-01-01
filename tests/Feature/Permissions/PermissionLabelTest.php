<?php

declare(strict_types=1);

namespace Tests\Feature\Permissions;

use Modules\Project\ProjectManagement\Services\ProjectPermissionLabels;
use Modules\RoleAndPermission\Services\PermissionLabel;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Every permission reads as plain Arabic and English on the roles and packages screens.
 */
class PermissionLabelTest extends TestCase
{
    /** @return array<string, array{string}> */
    public static function locales(): array
    {
        return ['Arabic' => ['ar'], 'English' => ['en']];
    }

    #[DataProvider('locales')]
    public function test_every_permission_is_named(string $locale): void
    {
        app()->setLocale($locale);
        $labels = trans('permission_labels');

        $missing = [];
        foreach ($this->names() as $name) {
            [$program, $rest, $action] = explode('.', $name);
            [$sub, $feature] = explode('*', $rest) + [1 => null];
            $missing[] = isset($labels['programs'][$program]) ? null : "program {$program}";
            $missing[] = isset($labels['sub_programs']["{$program}.{$sub}"]) ? null : "sub program {$program}.{$sub}";
            $missing[] = isset($labels['actions'][$action]) ? null : "action {$action}";
            $missing[] = $feature === null || $feature === $sub || isset($labels['features']["{$program}.{$rest}"]) ? null : "feature {$program}.{$rest}";
        }

        $this->assertSame([], array_values(array_unique(array_filter($missing))), "Add these to lang/{$locale}/permission_labels.php.");
    }

    #[DataProvider('locales')]
    public function test_two_permissions_never_look_the_same(string $locale): void
    {
        app()->setLocale($locale);

        $seen = [];
        foreach ($this->names() as $name) {
            $label = new PermissionLabel($name);
            $seen[implode(' > ', [$label->program(), $label->subProgram(), $label->feature(), $label->action()])][] = $name;
        }

        $this->assertSame([], array_filter($seen, fn (array $names) => count($names) > 1));
    }

    /** The packages screen tells rows apart by "sub program-feature-action", without the program. */
    #[DataProvider('locales')]
    public function test_rows_are_told_apart_without_their_program(string $locale): void
    {
        app()->setLocale($locale);

        $seen = [];
        foreach ($this->names() as $name) {
            $label = new PermissionLabel($name);
            $row = $label->subProgram().'-'.$label->feature();
            $this->assertSame(1, substr_count($row, '-'), $name);
            $seen[$row][substr($name, 0, strrpos($name, '.'))] = true;
        }

        $this->assertSame([], array_keys(array_filter($seen, fn (array $features) => count($features) > 1)));
    }

    public function test_arabic_names_hold_no_english_letters_and_no_stray_spaces(): void
    {
        foreach (['ar', 'en'] as $locale) {
            app()->setLocale($locale);
            foreach (trans('permission_labels') as $group) {
                foreach ($group as $key => $label) {
                    $this->assertSame(trim($label), $label, "{$locale} {$key}");
                    $pattern = $locale === 'ar' ? '/[A-Za-z]/' : '/[^\x20-\x7E]/';
                    // CV and CRM are written in English letters in English only.
                    $this->assertDoesNotMatchRegularExpression($pattern, $label, "{$locale} {$key}");
                }
            }
        }
    }

    #[DataProvider('locales')]
    public function test_no_name_is_left_from_a_removed_permission(string $locale): void
    {
        app()->setLocale($locale);
        $names = $this->names();
        $used = [
            'programs' => array_map(fn (string $name) => explode('.', $name)[0], $names),
            'sub_programs' => array_map(fn (string $name) => explode('*', substr($name, 0, strrpos($name, '.')))[0], $names),
            'features' => array_map(fn (string $name) => substr($name, 0, strrpos($name, '.')), $names),
            'actions' => array_map(fn (string $name) => substr($name, strrpos($name, '.') + 1), $names),
        ];

        foreach (trans('permission_labels') as $group => $labels) {
            $this->assertSame([], array_values(array_diff(array_keys($labels), $used[$group])), $group);
        }
    }

    public function test_a_name_says_what_and_where(): void
    {
        app()->setLocale('ar');
        $this->assertSame('تعديل الفروع (الهيكل التنظيمي)', (new PermissionLabel('human-resources.organization-list*branch.update'))->full());
        $this->assertSame('تعديل الفروع (ملف الشركة)', (new PermissionLabel('settings.company-profile*branch.update'))->full());
        $this->assertSame('حذف الأدوار', (new PermissionLabel('settings.roles*roles.delete'))->full());
        $this->assertSame('اعتماد المهام', (new PermissionLabel('employee-task.employee-tasks.approve'))->full());

        app()->setLocale('en');
        $this->assertSame('Update Branches (Organizational Structure)', (new PermissionLabel('human-resources.organization-list*branch.update'))->full());
    }

    public function test_a_permission_made_from_program_settings_keeps_its_own_name(): void
    {
        app()->setLocale('ar');
        $label = new PermissionLabel('human-resources.الموظفين الدائمين*0b0f3a52-7d0c-4c0e-9a51-7a4a0f7c1d11.create');

        $this->assertSame('إضافة الموظفين الدائمين', $label->full());
        $this->assertSame('الموظفين الدائمين', $label->subProgram());
        $this->assertSame('الموظفين الدائمين', $label->feature());
        $this->assertSame('الموارد البشرية', $label->program());
    }

    public function test_the_tree_keeps_every_permission_once(): void
    {
        app()->setLocale('ar');
        $tree = PermissionLabel::tree(array_map(fn (string $name) => ['key' => $name], $this->names()));

        $kept = [];
        array_walk_recursive($tree, function (string $name) use (&$kept) {
            $kept[] = $name;
        });
        $this->assertEqualsCanonicalizing($this->names(), $kept);
        $this->assertArrayHasKey('الفروع', $tree['الموارد البشرية']['الهيكل التنظيمي']);
    }

    #[DataProvider('locales')]
    public function test_every_permission_inside_a_project_is_named(string $locale): void
    {
        $titles = [];
        foreach (config('projectmanagement.permissions') as $name) {
            $title = ProjectPermissionLabels::row($name)['title'][$locale];
            $this->assertMatchesRegularExpression($locale === 'ar' ? '/^[\p{Arabic}\s]+$/u' : '/^[A-Z][A-Za-z ]+$/', $title, $name);
            $titles[] = $title;
        }

        $this->assertSame($titles, array_values(array_unique($titles)));
    }

    /** @return list<string> */
    private function names(): array
    {
        return array_values(config('permissions.permissions'));
    }
}
