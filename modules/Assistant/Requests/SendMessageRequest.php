<?php

declare(strict_types=1);

namespace Modules\Assistant\Requests;

use Illuminate\Foundation\Http\FormRequest;

class SendMessageRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'text' => ['required_without:files', 'nullable', 'string', 'max:2000'],
            'files' => ['nullable', 'array', 'max:'.config('assistant.import.max_files')],
            // What is in a file is checked when it is read. Its name only says how.
            'files.*' => ['file', 'max:'.config('assistant.import.max_kilobytes')],
            'conversation_id' => ['nullable', 'uuid'],
        ];
    }
}
