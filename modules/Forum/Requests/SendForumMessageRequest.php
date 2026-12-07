<?php

declare(strict_types=1);

namespace Modules\Forum\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Rule;
use Modules\Forum\Enums\ForumMessageType;

class SendForumMessageRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        $duration = $this->input('duration_seconds');
        if (is_string($duration) && str_contains($duration, ':')) {
            $seconds = self::labelToSeconds(trim($duration));
            if ($seconds !== null) {
                $this->merge(['duration_seconds' => $seconds]);
            }
        }

        $mentions = $this->input('mentions');
        if (is_string($mentions)) {
            $decoded = json_decode($mentions, true);
            if (! is_array($decoded)) {
                $decoded = $mentions === '' ? [] : [$mentions];
            }
            $this->merge(['mentions' => array_values($decoded)]);
        }
    }

    public function rules(): array
    {
        $type = $this->input('type', ForumMessageType::TEXT->value);

        return [
            'type' => ['sometimes', Rule::enum(ForumMessageType::class)],
            'body' => [
                Rule::requiredIf($type === ForumMessageType::TEXT->value),
                'nullable',
                'string',
                'max:5000',
            ],
            'attachment' => match ($type) {
                ForumMessageType::IMAGE->value => ['required_without:attachments', 'image', 'max:10240'],
                ForumMessageType::VOICE->value => ['required', 'file', 'mimetypes:audio/*,video/mp4,video/webm,application/ogg', 'max:20480'],
                ForumMessageType::FILE->value => ['required_without:attachments', 'file', 'max:20480'],
                default => ['prohibited'],
            },
            'attachments' => match ($type) {
                ForumMessageType::IMAGE->value, ForumMessageType::FILE->value => ['required_without:attachment', 'array', 'max:10'],
                default => ['prohibited'],
            },
            'attachments.*' => match ($type) {
                ForumMessageType::IMAGE->value => ['image', 'max:10240'],
                ForumMessageType::FILE->value => ['file', 'max:20480'],
                default => ['prohibited'],
            },
            'duration_seconds' => ['nullable', 'integer', 'min:0', 'max:3600'],
            'reply_to_id' => ['nullable', 'uuid'],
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

    /**
     * One message can carry a single `attachment` or a batch in `attachments[]`.
     * Voice stays a single file.
     *
     * @return array<int, UploadedFile>
     */
    public function attachments(): array
    {
        $files = [];
        $batch = $this->file('attachments', []);
        $batch = $batch instanceof UploadedFile ? [$batch] : (is_array($batch) ? $batch : []);

        foreach ($batch as $file) {
            if ($file instanceof UploadedFile) {
                $files[] = $file;
            }
        }

        $single = $this->file('attachment');
        if ($single instanceof UploadedFile) {
            $files[] = $single;
        }

        return $files;
    }

    public function messageType(): ForumMessageType
    {
        return ForumMessageType::from($this->input('type', ForumMessageType::TEXT->value));
    }

    public function durationSeconds(): ?int
    {
        return $this->filled('duration_seconds') ? (int) $this->input('duration_seconds') : null;
    }

    /**
     * Accept a waveform label such as "0:07" or "1:02:03" and return total seconds.
     */
    private static function labelToSeconds(string $label): ?int
    {
        $parts = explode(':', $label);
        if (count($parts) < 2 || count($parts) > 3) {
            return null;
        }

        $total = 0;
        foreach ($parts as $part) {
            if (! preg_match('/^\d+$/', $part)) {
                return null;
            }
            $total = ($total * 60) + (int) $part;
        }

        return $total;
    }
}
