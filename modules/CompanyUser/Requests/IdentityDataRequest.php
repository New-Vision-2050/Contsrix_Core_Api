<?php

declare(strict_types=1);

namespace Modules\CompanyUser\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Modules\CompanyUser\Commands\UpdateIdentityDataCommand;
use Modules\CompanyUser\Services\IdentitySections;
use Spatie\Permission\Exceptions\UnauthorizedException;

class IdentityDataRequest extends FormRequest
{
    public function authorize(IdentitySections $sections): bool
    {
        $closed = $sections->closed($this->user(), array_keys($this->all()), 'UPDATE');
        if ($closed !== []) {
            throw UnauthorizedException::forPermissions(['USER_PROFILE_IDENTITY_UPDATE']);
        }

        return true;
    }

    public function rules(): array
    {
        return [
            'passport' => 'nullable|string',
            'identity' => 'nullable|string|numeric',
            'border_number' => 'nullable|string|numeric',
            'entry_number' => 'nullable|string|numeric',

            'passport_start_date'=>'nullable',
            'identity_start_date'=>'nullable',
            'border_number_start_date'=>'nullable',
            'entry_number_start_date'=>'nullable',

            'passport_end_date' => 'required_with:passport_start_date|date|after:passport_start_date',
            'identity_end_date' => 'required_with:identity_start_date|date|after:identity_start_date',
            'border_number_end_date' => 'nullable|date|after:border_number_start_date',
            'entry_number_end_date' => 'required_with:entry_number_start_date|date|after:entry_number_start_date',

            'file_passport.*' => 'nullable',
            'file_identity.*' => 'nullable',
            'file_border_number.*' => 'nullable',
            'file_entry_number.*' => 'nullable',
            'file_work_permit.*' => 'nullable',
            'file_industrial_safety.*' => 'nullable',

            'work_permit_start_date'=>'nullable|string',
            'work_permit_end_date' => 'required_with:work_permit_start_date|date|after:work_permit_start_date',
            'work_permit' => 'nullable|numeric',

            'industrial_safety_start_date'=>'nullable|string',
            'industrial_safety_end_date' => 'required_with:industrial_safety_start_date|date|after:industrial_safety_start_date',
            'industrial_safety' => 'nullable|string',
        ];
    }
    public function messages(): array
    {
        return [
            'passport_end_date.required_with' => __('validation.identity.passport_end_date_required_with'),
            'passport_end_date.date' => __('validation.identity.passport_end_date_date'),
            'passport_end_date.after' => __('validation.identity.passport_end_date_after'),

            'identity_end_date.required_with' => __('validation.identity.identity_end_date_required_with'),
            'identity_end_date.date' => __('validation.identity.identity_end_date_date'),
            'identity_end_date.after' => __('validation.identity.identity_end_date_after'),

            'border_number_end_date.date' => __('validation.identity.border_number_end_date_date'),
            'border_number_end_date.after' => __('validation.identity.border_number_end_date_after'),

            'entry_number_end_date.required_with' => __('validation.identity.entry_number_end_date_required_with'),
            'entry_number_end_date.date' => __('validation.identity.entry_number_end_date_date'),
            'entry_number_end_date.after' => __('validation.identity.entry_number_end_date_after'),

            'work_permit_end_date.required_with' => __('validation.identity.work_permit_end_date_required_with'),
            'work_permit_end_date.date' => __('validation.identity.work_permit_end_date_date'),
            'work_permit_end_date.after' => __('validation.identity.work_permit_end_date_after'),

            'industrial_safety_end_date.required_with' => __('validation.identity.industrial_safety_end_date_required_with'),
            'industrial_safety_end_date.date' => __('validation.identity.industrial_safety_end_date_date'),
            'industrial_safety_end_date.after' => __('validation.identity.industrial_safety_end_date_after'),
        ];
    }
    public function updateIdentityDataCommand(): UpdateIdentityDataCommand
    {
        return new UpdateIdentityDataCommand(
            passport: $this->get('passport'),
            identity: $this->get('identity'),
            border_number: $this->get('border_number'),
            entry_number: $this->get('entry_number'),
            passport_start_date: $this->get('passport_start_date'),
            identity_start_date: $this->get('identity_start_date'),
            border_number_start_date: $this->get('border_number_start_date'),
            entry_number_start_date: $this->get('entry_number_start_date'),

            passport_end_date: $this->get('passport_end_date'),
            identity_end_date: $this->get('identity_end_date'),
            border_number_end_date: $this->get('border_number_end_date'),
            entry_number_end_date: $this->get('entry_number_end_date'),

            work_permit_start_date:$this->get('work_permit_start_date'),
            work_permit_end_date:$this->get('work_permit_end_date'),
            work_permit:$this->get('work_permit'),
            industrial_safety_start_date:$this->get('industrial_safety_start_date'),
            industrial_safety_end_date:$this->get('industrial_safety_end_date'),
            industrial_safety:$this->get('industrial_safety'),
        );
    }
}
