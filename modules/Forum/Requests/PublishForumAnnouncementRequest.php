<?php

declare(strict_types=1);

namespace Modules\Forum\Requests;

use Illuminate\Foundation\Http\FormRequest;

class PublishForumAnnouncementRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'title' => ['nullable', 'string', 'max:255'],
            'body' => ['required', 'string', 'max:10000'],
            'status' => ['sometimes', 'in:draft,published'],
            'notify' => ['sometimes', 'boolean'],
            'requires_ack' => ['sometimes', 'boolean'],
            'ack_all' => ['sometimes', 'boolean'],
            'ack_user_ids' => ['sometimes', 'array', 'max:200'],
            'ack_user_ids.*' => ['uuid'],
            'scheduled_for' => ['sometimes', 'nullable', 'date', 'after:now'],
            'attachments' => ['sometimes', 'array', 'max:10'],
            'attachments.*' => ['file', 'max:20480'],
        ];
    }
}
