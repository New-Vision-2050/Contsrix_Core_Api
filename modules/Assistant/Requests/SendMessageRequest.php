<?php

declare(strict_types=1);

namespace Modules\Assistant\Requests;

use Illuminate\Foundation\Http\FormRequest;

class SendMessageRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'text' => ['required', 'string', 'max:2000'],
            'conversation_id' => ['nullable', 'uuid'],
        ];
    }
}
