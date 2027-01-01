<?php

declare(strict_types=1);

namespace Modules\Reports\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;
use Modules\Reports\Enums\ReportEnums;
use Modules\RoleAndPermission\Access\ApiAccess;

class CreateEmployeesReportRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'user_ids'         => 'required|array|min:1|max:500',
            'user_ids.*'       => ['required', 'string', 'distinct', 'exists:users,id', ...$this->inTheProject()],
            'branch_id'        => 'nullable|string',
            'management_id'    => 'nullable|string',
            'date_from'        => 'required|date|before_or_equal:date_to',
            'date_to'          => 'required|date|after_or_equal:date_from',
            'name'             => 'nullable|array',
            'name.ar'          => 'nullable|string|max:255',
            'name.en'          => 'nullable|string|max:255',
            'report_language'  => ['nullable', 'string', 'in:' . implode(',', ReportEnums::reportLanguages())],
            'paper_size'       => ['nullable', 'string', 'in:' . implode(',', ReportEnums::paperSizes())],
            'print_orientation'=> ['nullable', 'string', 'in:' . implode(',', ReportEnums::printOrientations())],
        ];
    }

    /**
     * Somebody who may make the report of a project only, makes it of the people in that project.
     *
     * @return list<Exists>
     */
    private function inTheProject(): array
    {
        $projectIds = ApiAccess::projectsOfAnswer();

        return $projectIds === null ? [] : [Rule::exists('project_employees', 'user_id')->whereIn('project_id', $projectIds)];
    }

    /** @return string[] */
    public function getUserIds(): array
    {
        return array_values(array_map('strval', (array) $this->input('user_ids', [])));
    }

    public function getBranchId(): ?string
    {
        $v = $this->input('branch_id');
        return is_string($v) && $v !== '' && $v !== 'all' ? $v : null;
    }

    public function getManagementId(): ?string
    {
        $v = $this->input('management_id');
        return is_string($v) && $v !== '' && $v !== 'all' ? $v : null;
    }

    public function getDateFrom(): string
    {
        return (string) $this->input('date_from');
    }

    public function getDateTo(): string
    {
        return (string) $this->input('date_to');
    }

    public function getReportLanguage(): string
    {
        return (string) $this->input('report_language', ReportEnums::LANGUAGE_AR);
    }

    public function getPaperSize(): string
    {
        return (string) $this->input('paper_size', ReportEnums::PAPER_A4);
    }

    public function getPrintOrientation(): string
    {
        return (string) $this->input('print_orientation', ReportEnums::ORIENTATION_PORTRAIT);
    }

    public function getName(): ?array
    {
        $name = $this->input('name');
        return is_array($name) ? $name : null;
    }
}
