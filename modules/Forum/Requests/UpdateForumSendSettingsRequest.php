<?php

declare(strict_types=1);

namespace Modules\Forum\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Forum\Enums\ForumSendPermission;

class UpdateForumSendSettingsRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        $merged = [];
        foreach (['allow_images', 'allow_voice', 'allow_files', 'allow_reactions', 'allow_forward', 'allow_polls'] as $flag) {
            if ($this->exists($flag)) {
                $merged[$flag] = SaveForumGroupRequest::booleanValue($this->input($flag));
            }
        }

        if ($merged !== []) {
            $this->merge($merged);
        }
    }

    public function rules(): array
    {
        return [
            'send_permission' => ['required', Rule::enum(ForumSendPermission::class)],
            'allowed_user_ids' => ['sometimes', 'array'],
            'allowed_user_ids.*' => ['string'],
            'allow_images' => ['required', 'boolean'],
            'allow_voice' => ['required', 'boolean'],
            'allow_files' => ['required', 'boolean'],
            'allow_reactions' => ['sometimes', 'boolean'],
            'allow_forward' => ['sometimes', 'boolean'],
            'allow_polls' => ['sometimes', 'boolean'],
        ];
    }
}
