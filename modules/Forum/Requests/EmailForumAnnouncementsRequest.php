<?php

declare(strict_types=1);

namespace Modules\Forum\Requests;

use Illuminate\Foundation\Http\FormRequest;

class EmailForumAnnouncementsRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'subject' => ['required', 'string', 'max:200'],
            'body' => ['required', 'string', 'max:5000'],
            'announcement_ids' => ['required', 'array', 'min:1', 'max:10'],
            'announcement_ids.*' => ['uuid', 'distinct'],
            'to' => ['sometimes', 'array', 'max:100'],
            'to.*' => ['uuid', 'distinct'],
            'to_all' => ['sometimes', 'boolean'],
            'mentions' => ['sometimes', 'array', 'max:100'],
            'mentions.*' => ['uuid', 'distinct'],
        ];
    }

    /**
     * @return array<int, string>
     */
    public function announcementIds(): array
    {
        return array_values($this->validated('announcement_ids'));
    }

    /**
     * @return array<int, string>
     */
    public function toIds(): array
    {
        return array_values(array_filter(
            $this->validated('to') ?? [],
            fn ($id) => is_string($id) && $id !== '',
        ));
    }

    public function toAll(): bool
    {
        return (bool) ($this->validated('to_all') ?? false);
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
