<?php

declare(strict_types=1);

namespace Modules\Forum\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ReactToForumMessageRequest extends FormRequest
{
    public const EMOJIS = ['👍', '❤️', '😂', '😮', '😢', '🙏'];

    public function rules(): array
    {
        return [
            'emoji' => ['required', 'string', Rule::in(self::EMOJIS)],
        ];
    }
}
