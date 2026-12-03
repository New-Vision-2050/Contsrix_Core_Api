<?php

declare(strict_types=1);

namespace Modules\Forum\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateForumMessageRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'body' => ['required', 'string', 'max:5000'],
            'mentions' => ['sometimes', 'array'],
            'mentions.*' => ['uuid'],
        ];
    }

    /**
     * @return array<int, string>
     */
    public function mentionIds(): array
    {
        return array_values(array_filter(
            $this->validated('mentions') ?? [],
            fn ($id) => is_string($id) && $id !== '',
        ));
    }
}
