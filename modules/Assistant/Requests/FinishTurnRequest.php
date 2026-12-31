<?php

declare(strict_types=1);

namespace Modules\Assistant\Requests;

use Illuminate\Foundation\Http\FormRequest;

class FinishTurnRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'status' => ['required', 'in:done,failed'],
            'text' => ['nullable', 'string', 'max:20000'],
            'model' => ['nullable', 'string', 'max:255'],
            'input_tokens' => ['integer', 'min:0'],
            'output_tokens' => ['integer', 'min:0'],
            'cost_usd' => ['numeric', 'min:0'],
            'error' => ['nullable', 'string', 'max:255'],
        ];
    }
}
