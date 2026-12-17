<?php

declare(strict_types=1);

namespace Modules\Forum\Services;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Forum\Enums\ForumMemberRole;
use Modules\Forum\Enums\ForumSendPermission;
use Modules\Forum\Enums\ForumStatus;
use Modules\Forum\Events\ForumMembershipChanged;
use Modules\Forum\Models\ForumGroup;
use Modules\Forum\Models\ForumGroupMember;
use Modules\Forum\Models\ForumMember;
use Modules\Shared\Media\Services\FileUploadService;
use Modules\User\Models\User;

class ForumGroupService
{
    public function __construct(
        private ForumAccessService $access,
        private ForumLocator $forums,
        private ForumActivityLogger $activity,
        private FileUploadService $fileUploadService,
    ) {}

    public function query(): Builder
    {
        return ForumGroup::query()
            ->where('company_id', tenant('id'))
            ->withCount([
                'members',
                'members as admins_count' => fn (Builder $q) => $q->where('role', ForumMemberRole::ADMIN->value),
            ]);
    }

    public function find(string $id, ?string $forumId = null): ForumGroup
    {
        return $this->query()
            ->with(['lastMessage.sender', 'media'])
            ->when($forumId, fn (Builder $q) => $q->where('forum_id', $forumId))
            ->findOrFail($id);
    }

    /**
     * @return Collection<int, array{group: ForumGroup, access: array<string, mixed>, unread: int}>
     */
    public function listFor(
        User $user,
        string $scope = 'all',
        ?string $search = null,
        ?string $forumId = null,
        ?string $status = null,
        bool $activeOnly = false,
        ?string $sendPermission = null,
    ): Collection {
        $query = $this->query()->with(['lastMessage.sender', 'media']);

        if ($forumId !== null && $forumId !== '') {
            $query->where('forum_id', $forumId);
        }

        if ($activeOnly) {
            $query->where('status', ForumStatus::ACTIVE->value);
        } elseif (in_array($status, [ForumStatus::ACTIVE->value, ForumStatus::ARCHIVED->value], true)) {
            $query->where('status', $status);
        }

        if (in_array($sendPermission, array_column(ForumSendPermission::cases(), 'value'), true)) {
            $query->where('send_permission', $sendPermission);
        }

        if ($search !== null && $search !== '') {
            $query->where('name', 'like', '%' . $search . '%');
        }

        $groups = $query->get();

        $memberships = ForumGroupMember::query()
            ->where('user_id', $user->id)
            ->whereIn('group_id', $groups->pluck('id'))
            ->get()
            ->keyBy('group_id');

        $unread = $this->unreadCounts((string) $user->id);

        $rows = $groups->map(fn (ForumGroup $group) => [
            'group' => $group,
            'access' => $this->access->accessFor($group, $user, $memberships->get($group->id)),
            'unread' => $unread[$group->id] ?? 0,
        ]);

        if ($scope === 'mine') {
            $rows = $rows->filter(fn (array $row) => $row['access']['is_member']);
        } elseif ($scope === 'others') {
            $rows = $rows->reject(fn (array $row) => $row['access']['is_member']);
        }

        return $rows
            ->sortByDesc(fn (array $row) => $row['group']->lastMessage?->created_at?->timestamp ?? $row['group']->created_at?->timestamp ?? 0)
            ->values();
    }

    /**
     * @return array<string, int> group_id => unread messages for the user
     */
    public function unreadCounts(string $userId): array
    {
        return DB::table('forum_messages as m')
            ->join('forum_group_members as gm', function ($join) use ($userId) {
                $join->on('gm.group_id', '=', 'm.group_id')->where('gm.user_id', '=', $userId);
            })
            ->where('m.sender_id', '!=', $userId)
            ->whereNull('m.deleted_at')
            ->where(function ($q) {
                $q->whereNull('gm.last_read_at')->orWhereColumn('m.created_at', '>', 'gm.last_read_at');
            })
            ->groupBy('m.group_id')
            ->selectRaw('m.group_id, count(*) as total')
            ->pluck('total', 'group_id')
            ->map(fn ($total) => (int) $total)
            ->all();
    }

    /**
     * Unread messages in one group, and in its forum, for each user.
     * The new message is already stored, so these numbers are the badge to show.
     *
     * @param array<int, string> $userIds
     * @return array<string, array{group: int, forum: int}>
     */
    public function unreadSnapshot(string $groupId, ?string $forumId, array $userIds): array
    {
        $userIds = array_values(array_unique(array_filter($userIds, fn ($id) => $id !== '')));
        if ($userIds === []) {
            return [];
        }

        $unread = function () use ($userIds) {
            return DB::table('forum_messages as m')
                ->join('forum_group_members as gm', function ($join) use ($userIds) {
                    $join->on('gm.group_id', '=', 'm.group_id')->whereIn('gm.user_id', $userIds);
                })
                ->whereNull('m.deleted_at')
                ->whereColumn('m.sender_id', '!=', 'gm.user_id')
                ->where(function ($query) {
                    $query->whereNull('gm.last_read_at')->orWhereColumn('m.created_at', '>', 'gm.last_read_at');
                });
        };

        $groupCounts = $groupId === ''
            ? collect()
            : $unread()
                ->where('m.group_id', $groupId)
                ->groupBy('gm.user_id')
                ->selectRaw('gm.user_id, count(*) as total')
                ->pluck('total', 'user_id');

        $forumCounts = collect();
        if ($forumId !== null && $forumId !== '') {
            $forumCounts = $unread()
                ->join('forum_groups as g', 'g.id', '=', 'm.group_id')
                ->where('g.forum_id', $forumId)
                ->where('g.status', ForumStatus::ACTIVE->value)
                ->groupBy('gm.user_id')
                ->selectRaw('gm.user_id, count(*) as total')
                ->pluck('total', 'user_id');
        }

        $snapshot = [];
        foreach ($userIds as $userId) {
            $snapshot[$userId] = [
                'group' => (int) ($groupCounts[$userId] ?? 0),
                'forum' => (int) ($forumCounts[$userId] ?? 0),
            ];
        }

        return $snapshot;
    }

    public function forumUnreadCount(string $userId, string $forumId): int
    {
        if ($forumId === '') {
            return 0;
        }

        return $this->unreadSnapshot('', $forumId, [$userId])[$userId]['forum'] ?? 0;
    }

    /**
     * @param array<string, mixed> $data
     * @param array<int, array<string, mixed>> $members
     */
    public function create(array $data, User $creator, ?UploadedFile $icon, array $members = []): ForumGroup
    {
        return DB::transaction(function () use ($data, $creator, $icon, $members) {
            if (empty($data['forum_id'])) {
                $data['forum_id'] = $this->forums->defaultForum()->id;
            }

            $group = ForumGroup::query()->create($data + ['created_by' => $creator->id]);

            if ($icon !== null) {
                $this->fileUploadService->uploadFile(
                    model: $group,
                    file: $icon,
                    filePath: 'forum/groups',
                    collectionName: ForumGroup::ICON_COLLECTION,
                    visibility: 'private',
                );
            }

            if ($members !== []) {
                $this->syncMembers($group, $members);
            }

            $this->activity->log(
                (string) $group->forum_id,
                $creator,
                'group.created',
                'group',
                (string) $group->id,
                $group->name,
            );

            return $group;
        });
    }

    /**
     * @param array<string, mixed> $data
     */
    public function update(ForumGroup $group, array $data, ?UploadedFile $icon, ?User $actor = null): ForumGroup
    {
        $before = $group->only(['name', 'description', 'category', 'show_name_in_chat']);
        $profileChanged = $icon !== null || $this->profileChanged($group, $data);
        $group->update($data);

        if ($icon !== null) {
            $this->fileUploadService->uploadFile(
                model: $group,
                file: $icon,
                filePath: 'forum/groups',
                collectionName: ForumGroup::ICON_COLLECTION,
                visibility: 'private',
            );
        }

        if ($profileChanged) {
            $this->dispatchMembership(
                $group->members()->pluck('user_id')->map(fn ($id) => (string) $id)->all(),
                (string) $group->id,
                'updated',
                (string) $group->forum_id,
            );
        }

        $this->activity->log(
            (string) $group->forum_id,
            $actor,
            'group.updated',
            'group',
            (string) $group->id,
            $group->name,
            $before,
            $group->only(['name', 'description', 'category', 'show_name_in_chat']),
        );

        return $group;
    }

    public function setStatus(ForumGroup $group, ForumStatus $status, ?User $actor = null): ForumGroup
    {
        $before = ['status' => $group->status instanceof ForumStatus ? $group->status->value : $group->status];
        $group->update(['status' => $status->value]);

        $this->activity->log(
            (string) $group->forum_id,
            $actor,
            $status === ForumStatus::ARCHIVED ? 'group.archived' : 'group.updated',
            'group',
            (string) $group->id,
            $group->name,
            $before,
            ['status' => $status->value],
        );

        return $group;
    }

    public function delete(ForumGroup $group): void
    {
        $memberIds = $group->members()->pluck('user_id')->all();
        $groupId = $group->id;
        $forumId = (string) $group->forum_id;

        DB::transaction(function () use ($group) {
            $group->messages()->each(fn ($message) => $message->clearMediaCollection());
            $group->delete();
        });

        $this->dispatchMembership($memberIds, $groupId, 'group_deleted', $forumId);
    }

    /**
     * Add people without removing anyone already in the group.
     * New people join as members and are added to the parent forum.
     *
     * @param array<int, string> $userIds
     */
    public function addMembers(ForumGroup $group, array $userIds, ?User $actor = null): void
    {
        $ids = collect($userIds)
            ->map(fn ($id) => trim((string) $id))
            ->filter(fn (string $id) => $id !== '')
            ->unique()
            ->values();

        if ($ids->isEmpty()) {
            throw ValidationException::withMessages([
                'user_ids' => [__('forum::forum.members_required')],
            ]);
        }

        $known = User::query()
            ->whereIn('id', $ids)
            ->pluck('id')
            ->map(fn ($id) => (string) $id);

        if ($ids->diff($known)->isNotEmpty()) {
            throw ValidationException::withMessages([
                'user_ids' => [__('forum::forum.unknown_members')],
            ]);
        }

        $existing = $group->members()->get()->keyBy(fn (ForumGroupMember $member) => (string) $member->user_id);
        $incoming = $ids->reject(fn (string $id) => $existing->has($id))->values();

        if ($incoming->isNotEmpty()) {
            $payload = $existing->map(fn (ForumGroupMember $member) => [
                'user_id' => (string) $member->user_id,
                'role' => $member->role instanceof ForumMemberRole ? $member->role->value : (string) $member->role,
                'can_send' => (bool) $member->can_send,
            ])->values()->all();

            foreach ($incoming as $userId) {
                $payload[] = [
                    'user_id' => $userId,
                    'role' => ForumMemberRole::MEMBER->value,
                ];
            }

            $this->syncMembers($group, $payload, $actor);
        }

        $this->attachForumMembers($group, $ids->all());
    }

    /**
     * Replace the group's member list.
     *
     * @param array<int, array{user_id: string, role?: string, can_send?: bool}> $members
     */
    public function syncMembers(ForumGroup $group, array $members, ?User $actor = null): void
    {
        $incoming = collect($members)
            ->filter(fn ($row) => is_array($row) && ($row['user_id'] ?? '') !== '')
            ->keyBy(fn ($row) => (string) $row['user_id']);

        $existing = $group->members()->with('user:id,name')->get()
            ->keyBy(fn (ForumGroupMember $member) => (string) $member->user_id);

        if ($incoming->isEmpty() && $existing->isNotEmpty()) {
            throw ValidationException::withMessages([
                'members' => [__('forum::forum.members_empty_forbidden')],
            ]);
        }

        $knownUsers = User::query()
            ->whereIn('id', $incoming->keys())
            ->get(['id', 'name'])
            ->keyBy(fn (User $user) => (string) $user->id);

        $validIds = $incoming->keys()->filter(
            fn ($id) => $existing->has($id) || $knownUsers->has($id),
        )->values();

        $removed = $existing->keys()->diff($validIds)->values()->all();
        $joined = [];

        DB::transaction(function () use ($group, $incoming, $validIds, $existing, $removed, &$joined) {
            if ($removed !== []) {
                $group->members()->whereIn('user_id', $removed)->delete();
            }

            foreach ($validIds as $userId) {
                $row = $incoming[$userId] ?? [];
                $attributes = [
                    'role' => $row['role'] ?? ForumMemberRole::MEMBER->value,
                ];
                if (array_key_exists('can_send', $row)) {
                    $attributes['can_send'] = (bool) $row['can_send'];
                } elseif (! $existing->has($userId)) {
                    $attributes['can_send'] = false;
                }

                if ($existing->has($userId)) {
                    $existing[$userId]->update($attributes);
                    continue;
                }

                $group->members()->create($attributes + ['user_id' => $userId, 'last_read_at' => now()]);
                $joined[] = $userId;
            }
        });

        $label = function (string $id) use ($existing, $knownUsers, $incoming): string {
            $name = $existing->get($id)?->user?->name ?? $knownUsers->get($id)?->name ?? $id;
            $role = $incoming[$id]['role']
                ?? ($existing->get($id)?->role instanceof ForumMemberRole
                    ? $existing->get($id)->role->value
                    : ($existing->get($id)?->role ?? ForumMemberRole::MEMBER->value));

            return $name . ' (' . $role . ')';
        };

        $forumId = (string) $group->forum_id;
        $this->activity->log(
            $forumId,
            $actor,
            'group.members_updated',
            'group',
            (string) $group->id,
            $group->name,
            ['members' => $existing->keys()->map(fn ($id) => $label((string) $id))->values()->all()],
            [
                'members' => $validIds->map(fn ($id) => $label((string) $id))->values()->all(),
                'added' => collect($joined)->map(fn ($id) => $label((string) $id))->values()->all(),
                'removed' => collect($removed)->map(fn ($id) => $label((string) $id))->values()->all(),
            ],
        );
        $this->dispatchMembership($removed, $group->id, 'removed', $forumId);
        $this->dispatchMembership($joined, $group->id, 'joined', $forumId);
        $this->dispatchMembership(
            $validIds->diff($joined)->values()->all(),
            $group->id,
            'updated',
            $forumId,
        );
    }

    /**
     * @param array<string, mixed> $settings
     * @param array<int, string> $allowedUserIds Members allowed to send (specific_members mode)
     */
    public function updateSendSettings(ForumGroup $group, array $settings, array $allowedUserIds, ?User $actor = null): ForumGroup
    {
        $before = [
            'send_permission' => $group->send_permission instanceof ForumSendPermission ? $group->send_permission->value : $group->send_permission,
            'allow_images' => $group->allow_images,
            'allow_voice' => $group->allow_voice,
            'allow_files' => $group->allow_files,
            'allow_reactions' => $group->allow_reactions,
            'allow_forward' => $group->allow_forward,
            'allow_polls' => $group->allow_polls,
        ];

        DB::transaction(function () use ($group, $settings, $allowedUserIds) {
            $group->update($settings);

            if ($group->send_permission === ForumSendPermission::SPECIFIC_MEMBERS) {
                $group->members()->update(['can_send' => false]);
                $group->members()->whereIn('user_id', $allowedUserIds)->update(['can_send' => true]);
            }
        });

        $group->refresh();
        $this->activity->log(
            (string) $group->forum_id,
            $actor,
            'group.send_settings_updated',
            'group',
            (string) $group->id,
            $group->name,
            $before,
            [
                'send_permission' => $group->send_permission instanceof ForumSendPermission ? $group->send_permission->value : $group->send_permission,
                'allow_images' => $group->allow_images,
                'allow_voice' => $group->allow_voice,
                'allow_files' => $group->allow_files,
                'allow_reactions' => $group->allow_reactions,
                'allow_forward' => $group->allow_forward,
                'allow_polls' => $group->allow_polls,
            ],
        );
        $this->dispatchMembership($group->members()->pluck('user_id')->all(), $group->id, 'updated', (string) $group->forum_id);

        return $group;
    }

    public function markRead(ForumGroup $group, User $user): void
    {
        $latest = DB::table('forum_messages')->where('group_id', $group->id)->max('created_at');
        $readAt = now();
        if (is_string($latest) && $latest !== '' && $readAt->lt($latest)) {
            $readAt = \Illuminate\Support\Carbon::parse($latest);
        }

        ForumGroupMember::query()
            ->where('group_id', $group->id)
            ->where('user_id', $user->id)
            ->update(['last_read_at' => $readAt]);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function profileChanged(ForumGroup $group, array $data): bool
    {
        foreach (['name', 'description'] as $field) {
            if (array_key_exists($field, $data) && (string) ($data[$field] ?? '') !== (string) ($group->{$field} ?? '')) {
                return true;
            }
        }

        if (array_key_exists('show_name_in_chat', $data) && (bool) $data['show_name_in_chat'] !== (bool) $group->show_name_in_chat) {
            return true;
        }

        return false;
    }

    /**
     * @param array<int, string> $userIds
     */
    private function attachForumMembers(ForumGroup $group, array $userIds): void
    {
        $forumId = (string) ($group->forum_id ?? '');
        if ($forumId === '' || $userIds === []) {
            return;
        }

        $current = ForumMember::query()
            ->where('forum_id', $forumId)
            ->whereIn('user_id', $userIds)
            ->pluck('user_id')
            ->map(fn ($id) => (string) $id);

        foreach (collect($userIds)->map(fn ($id) => (string) $id)->unique()->diff($current) as $userId) {
            ForumMember::query()->create([
                'forum_id' => $forumId,
                'user_id' => $userId,
            ]);
        }
    }

    /**
     * @param array<int, string> $userIds
     */
    private function dispatchMembership(array $userIds, string $groupId, string $change, ?string $forumId = null): void
    {
        if ($userIds === []) {
            return;
        }

        event(new ForumMembershipChanged(array_values($userIds), $groupId, $change, $forumId));
    }
}
