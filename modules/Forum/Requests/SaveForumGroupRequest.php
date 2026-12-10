<?php

declare(strict_types=1);

namespace Modules\Forum\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Forum\Enums\ForumMemberRole;
use Modules\Forum\Enums\ForumSendPermission;

class SaveForumGroupRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        $flags = [
            'show_name_in_chat',
            'allow_images',
            'allow_voice',
            'allow_files',
            'allow_reactions',
            'allow_forward',
            'allow_polls',
        ];

        $merged = [];
        foreach ($flags as $flag) {
            if ($this->exists($flag)) {
                $merged[$flag] = self::booleanValue($this->input($flag));
            }
        }

        $members = $this->input('members');
        if (is_array($members)) {
            foreach ($members as $index => $member) {
                if (is_array($member) && array_key_exists('can_send', $member)) {
                    $members[$index]['can_send'] = self::booleanValue($member['can_send']);
                }
            }
            $merged['members'] = $members;
        }

        if ($merged !== []) {
            $this->merge($merged);
        }
    }

    public function rules(): array
    {
        $required = $this->route('id') === null ? 'required' : 'sometimes';

        return [
            'name' => [$required, 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:2000'],
            'icon' => ['nullable', 'image', 'max:5120'],
            'category' => ['sometimes', 'nullable', 'string', 'max:255'],
            'show_name_in_chat' => ['sometimes', 'boolean'],
            'send_permission' => ['sometimes', Rule::enum(ForumSendPermission::class)],
            'allow_images' => ['sometimes', 'boolean'],
            'allow_voice' => ['sometimes', 'boolean'],
            'allow_files' => ['sometimes', 'boolean'],
            'allow_reactions' => ['sometimes', 'boolean'],
            'allow_forward' => ['sometimes', 'boolean'],
            'allow_polls' => ['sometimes', 'boolean'],
            'members' => ['sometimes', 'array'],
            'members.*.user_id' => ['required', 'string'],
            'members.*.role' => ['sometimes', Rule::enum(ForumMemberRole::class)],
            'members.*.can_send' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function groupData(): array
    {
        return $this->safe()->only([
            'name',
            'description',
            'category',
            'show_name_in_chat',
            'send_permission',
            'allow_images',
            'allow_voice',
            'allow_files',
            'allow_reactions',
            'allow_forward',
            'allow_polls',
        ]);
    }

    /**
     * Multipart forms send booleans as the strings "true" and "false".
     */
    public static function booleanValue(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        return in_array(strtolower(trim((string) $value)), ['1', 'true', 'on', 'yes'], true);
    }
}
