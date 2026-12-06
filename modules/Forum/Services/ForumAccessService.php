<?php

declare(strict_types=1);

namespace Modules\Forum\Services;

use Modules\Forum\Enums\ForumMemberRole;
use Modules\Forum\Enums\ForumMessageType;
use Modules\Forum\Enums\ForumSendPermission;
use Modules\Forum\Enums\ForumStatus;
use Modules\Forum\Enums\ForumVisibility;
use Modules\Forum\Models\Forum;
use Modules\Forum\Models\ForumAdmin;
use Modules\Forum\Models\ForumGroup;
use Modules\Forum\Models\ForumGroupMember;
use Modules\Forum\Models\ForumMember;
use Modules\RoleAndPermission\Enums\Permission;
use Modules\User\Models\User;

class ForumAccessService
{
    /**
     * True when the user's role includes any forum management permission.
     * Mobile reads this as is_forum_admin. It is not a role-name check.
     */
    public function isForumAdmin(User $user): bool
    {
        foreach ([
            Permission::FORUM_CREATE(),
            Permission::FORUM_UPDATE(),
            Permission::FORUM_ARCHIVE(),
            Permission::FORUM_GROUP_CREATE(),
            Permission::FORUM_GROUP_UPDATE(),
            Permission::FORUM_ANNOUNCEMENT_CREATE(),
            Permission::FORUM_MEMBER_UPDATE(),
            Permission::FORUM_ADMIN_UPDATE(),
            Permission::FORUM_REPORT_UPDATE(),
        ] as $permission) {
            if ($this->allows($user, $permission)) {
                return true;
            }
        }

        return false;
    }

    public function allows(User $user, string $permission): bool
    {
        return $user->can($permission);
    }

    public function assertAllows(User $user, string $permission): void
    {
        abort_unless($this->allows($user, $permission), 403, __('forum::forum.only_admins'));
    }

    public function assertForumAdmin(User $user): void
    {
        abort_unless($this->isForumAdmin($user), 403, __('forum::forum.only_admins'));
    }

    /**
     * Company-role buttons. These stay false for someone who was only
     * assigned admin of one forum or one group. Use capabilitiesFor() inside a forum.
     *
     * @return array<string, bool>
     */
    public function capabilities(User $user): array
    {
        return [
            'can_create' => $this->allows($user, Permission::FORUM_CREATE()),
            'can_update' => $this->allows($user, Permission::FORUM_UPDATE()),
            'can_archive' => $this->allows($user, Permission::FORUM_ARCHIVE()),
            'can_restore' => $this->allows($user, Permission::FORUM_RESTORE()),
            'can_manage_members' => $this->allows($user, Permission::FORUM_MEMBER_UPDATE()),
            'can_manage_admins' => $this->allows($user, Permission::FORUM_ADMIN_UPDATE()),
            'can_create_groups' => $this->allows($user, Permission::FORUM_GROUP_CREATE()),
            'can_update_groups' => $this->allows($user, Permission::FORUM_GROUP_UPDATE()),
            'can_delete_groups' => $this->allows($user, Permission::FORUM_GROUP_DELETE()),
            'can_archive_groups' => $this->allows($user, Permission::FORUM_GROUP_ARCHIVE()),
            'can_restore_groups' => $this->allows($user, Permission::FORUM_GROUP_RESTORE()),
            'can_publish_announcements' => false,
            'can_delete_announcements' => false,
            'can_review_reports' => $this->allows($user, Permission::FORUM_REPORT_UPDATE()),
        ];
    }

    /**
     * Buttons inside one forum. A forum admin record turns on that forum's
     * actions. A group admin can edit the groups they administer.
     *
     * @return array<string, bool>
     */
    public function capabilitiesFor(User $user, Forum $forum): array
    {
        $capabilities = $this->capabilities($user);
        $admin = $this->adminRecord($user, (string) $forum->id);
        $managesGroups = $admin !== null && (bool) $admin->can_manage_groups;

        if ($managesGroups) {
            $capabilities['can_manage_members'] = true;
            $capabilities['can_create_groups'] = true;
            $capabilities['can_update_groups'] = true;
        } elseif ($this->adminsGroupIn($user, (string) $forum->id)) {
            $capabilities['can_manage_members'] = true;
            $capabilities['can_update_groups'] = true;
        }

        if ($admin !== null) {
            $capabilities['can_review_reports'] = true;
        }

        $canPublish = $admin !== null && (bool) $admin->can_publish_announcements;
        $capabilities['can_publish_announcements'] = $canPublish;
        $capabilities['can_delete_announcements'] = $canPublish;

        return $capabilities;
    }

    public function canPickEmployees(User $user): bool
    {
        if ($this->allows($user, Permission::FORUM_CREATE())
            || $this->allows($user, Permission::FORUM_GROUP_CREATE())
            || $this->allows($user, Permission::FORUM_MEMBER_UPDATE())
            || $this->allows($user, Permission::FORUM_ADMIN_UPDATE())) {
            return true;
        }

        if (ForumAdmin::query()->where('user_id', $user->id)->where('can_manage_groups', true)->exists()) {
            return true;
        }

        return ForumGroupMember::query()
            ->where('user_id', $user->id)
            ->where('role', ForumMemberRole::ADMIN->value)
            ->exists();
    }

    public function adminRecord(User $user, string $forumId): ?ForumAdmin
    {
        if ($forumId === '') {
            return null;
        }

        $key = (string) $user->id . '|' . $forumId;
        if (array_key_exists($key, $this->adminRecords)) {
            return $this->adminRecords[$key];
        }

        return $this->adminRecords[$key] = ForumAdmin::query()
            ->where('forum_id', $forumId)
            ->where('user_id', $user->id)
            ->first();
    }

    public function isForumManager(User $user, string $forumId): bool
    {
        if ($forumId === '') {
            return false;
        }

        return $this->isForumAdmin($user) || $this->adminRecord($user, $forumId) !== null;
    }

    public function canManageGroups(User $user, Forum $forum): bool
    {
        return $this->allows($user, Permission::FORUM_GROUP_CREATE())
            || $this->allows($user, Permission::FORUM_GROUP_UPDATE())
            || $this->forumAdminManagesGroups($user, (string) $forum->id);
    }

    public function canCreateGroup(User $user, ?Forum $forum): bool
    {
        if ($this->allows($user, Permission::FORUM_GROUP_CREATE())) {
            return true;
        }

        return $forum !== null && $this->forumAdminManagesGroups($user, (string) $forum->id);
    }

    public function canManageForumMembers(User $user, Forum $forum): bool
    {
        return $this->allows($user, Permission::FORUM_MEMBER_UPDATE())
            || $this->forumAdminManagesGroups($user, (string) $forum->id);
    }

    public function canEditGroup(User $user, ForumGroup $group, ?ForumGroupMember $member = null): bool
    {
        if ($this->allows($user, Permission::FORUM_GROUP_UPDATE())) {
            return true;
        }

        $member ??= $this->membership($group, $user);
        if ($member?->role === ForumMemberRole::ADMIN) {
            return true;
        }

        return $this->forumAdminManagesGroups($user, (string) ($group->forum_id ?? ''));
    }

    public function canEditGroupMembers(User $user, ForumGroup $group, ?ForumGroupMember $member = null): bool
    {
        return $this->allows($user, Permission::FORUM_MEMBER_UPDATE())
            || $this->canEditGroup($user, $group, $member);
    }

    public function assertCanCreateGroup(User $user, ?Forum $forum): void
    {
        abort_unless($this->canCreateGroup($user, $forum), 403, __('forum::forum.only_admins'));
    }

    public function assertCanManageForumMembers(User $user, Forum $forum): void
    {
        abort_unless($this->canManageForumMembers($user, $forum), 403, __('forum::forum.only_admins'));
    }

    public function assertCanEditGroup(User $user, ForumGroup $group, ?ForumGroupMember $member = null): void
    {
        abort_unless($this->canEditGroup($user, $group, $member), 403, __('forum::forum.only_admins'));
    }

    public function assertCanEditGroupMembers(User $user, ForumGroup $group, ?ForumGroupMember $member = null): void
    {
        abort_unless($this->canEditGroupMembers($user, $group, $member), 403, __('forum::forum.only_admins'));
    }

    /**
     * Publishing and deleting announcements belongs to this forum's admins
     * who were given the flag when the forum was published. A company role
     * that includes the announcement permission is not enough.
     */
    public function canPublishAnnouncements(User $user, Forum $forum): bool
    {
        $admin = $this->adminRecord($user, (string) $forum->id);

        return $admin !== null && (bool) $admin->can_publish_announcements;
    }

    public function canDeleteAnnouncements(User $user, Forum $forum): bool
    {
        return $this->canPublishAnnouncements($user, $forum);
    }

    /**
     * @return array<int, string>
     */
    public function publishingForumIds(User $user): array
    {
        return ForumAdmin::query()
            ->where('user_id', $user->id)
            ->where('can_publish_announcements', true)
            ->pluck('forum_id')
            ->map(fn ($id) => (string) $id)
            ->all();
    }

    public function canReviewReports(User $user, ?Forum $forum = null): bool
    {
        if ($this->allows($user, Permission::FORUM_REPORT_LIST())
            || $this->allows($user, Permission::FORUM_REPORT_UPDATE())) {
            return true;
        }

        return $forum !== null && $this->adminRecord($user, (string) $forum->id) !== null;
    }

    public function assertCanManageGroups(User $user, Forum $forum): void
    {
        abort_unless($this->canManageGroups($user, $forum), 403, __('forum::forum.only_admins'));
    }

    public function assertCanPublish(User $user, Forum $forum): void
    {
        abort_unless($this->canPublishAnnouncements($user, $forum), 403, __('forum::forum.announcements_forbidden'));
    }

    public function assertCanReview(User $user, Forum $forum): void
    {
        abort_unless($this->canReviewReports($user, $forum), 403, __('forum::forum.only_admins'));
    }

    public function canSeeForum(User $user, Forum $forum): bool
    {
        if ($forum->status !== ForumStatus::ACTIVE) {
            return false;
        }

        if ($this->isForumManager($user, (string) $forum->id)) {
            return true;
        }

        if (ForumMember::query()->where('forum_id', $forum->id)->where('user_id', $user->id)->exists()) {
            return true;
        }

        if ($forum->visibility === ForumVisibility::COMPANY) {
            return true;
        }

        $branchIds = array_map('strval', $forum->branch_ids ?? []);
        $candidates = array_filter([
            (string) ($user->professionalData?->branch_id ?? ''),
            (string) ($user->professionalData?->management_id ?? ''),
            (string) ($user->professionalData?->department_id ?? ''),
            (string) ($user->management_hierarchy_id ?? ''),
        ]);

        if ($branchIds !== [] && array_intersect($candidates, $branchIds) !== []) {
            return true;
        }

        $projectIds = array_map('strval', $forum->project_ids ?? []);
        if ($projectIds === []) {
            return false;
        }

        return $user->projects()->whereIn('projects.id', $projectIds)->exists();
    }

    public function assertCanOpen(User $user, Forum $forum): void
    {
        abort_unless(
            $this->canSeeForum($user, $forum) || $this->isForumManager($user, (string) $forum->id),
            403,
            __('forum::forum.forum_forbidden'),
        );
    }

    public function membership(ForumGroup $group, User $user): ?ForumGroupMember
    {
        return ForumGroupMember::query()
            ->where('group_id', $group->id)
            ->where('user_id', $user->id)
            ->first();
    }

    public function canView(ForumGroup $group, User $user, ?ForumGroupMember $member = null): bool
    {
        return $this->isForumAdmin($user)
            || $member !== null
            || $this->isForumManager($user, (string) ($group->forum_id ?? ''));
    }

    public function canSend(ForumGroup $group, User $user, ?ForumGroupMember $member = null): bool
    {
        if ($this->isForumAdmin($user) || $this->isForumManager($user, (string) ($group->forum_id ?? ''))) {
            return true;
        }

        if ($member === null) {
            return false;
        }

        if ($member->role === ForumMemberRole::ADMIN) {
            return true;
        }

        return match ($group->send_permission) {
            ForumSendPermission::ALL_MEMBERS => true,
            ForumSendPermission::SPECIFIC_MEMBERS => $member->can_send,
            default => false,
        };
    }

    /**
     * @return array<int, string>
     */
    public function allowedTypes(ForumGroup $group, User $user, ?ForumGroupMember $member = null): array
    {
        if (! $this->canSend($group, $user, $member)) {
            return [];
        }

        $types = [ForumMessageType::TEXT->value];

        if ($group->allow_images) {
            $types[] = ForumMessageType::IMAGE->value;
        }
        if ($group->allow_voice) {
            $types[] = ForumMessageType::VOICE->value;
        }
        if ($group->allow_files) {
            $types[] = ForumMessageType::FILE->value;
        }

        return $types;
    }

    /**
     * @return array<string, mixed>
     */
    public function accessFor(ForumGroup $group, User $user, ?ForumGroupMember $member = null): array
    {
        return [
            'group_id' => $group->id,
            'is_member' => $member !== null,
            'my_role' => $member?->role->value,
            'can_read' => $this->canView($group, $user, $member),
            'can_send' => $this->canSend($group, $user, $member),
            'allowed_message_types' => $this->allowedTypes($group, $user, $member),
            'can_manage' => $this->canEditGroup($user, $group, $member),
        ];
    }

    public function assertCanView(ForumGroup $group, User $user): ?ForumGroupMember
    {
        $member = $this->membership($group, $user);
        abort_unless($this->canView($group, $user, $member), 403, __('forum::forum.not_member'));

        return $member;
    }

    /** @var array<string, ForumAdmin|null> */
    private array $adminRecords = [];

    /** @var array<string, bool> */
    private array $groupAdminForums = [];

    private function forumAdminManagesGroups(User $user, string $forumId): bool
    {
        if ($forumId === '') {
            return false;
        }

        $admin = $this->adminRecord($user, $forumId);

        return $admin !== null && (bool) $admin->can_manage_groups;
    }

    private function adminsGroupIn(User $user, string $forumId): bool
    {
        if ($forumId === '') {
            return false;
        }

        $key = (string) $user->id . '|' . $forumId;
        if (array_key_exists($key, $this->groupAdminForums)) {
            return $this->groupAdminForums[$key];
        }

        return $this->groupAdminForums[$key] = ForumGroupMember::query()
            ->where('user_id', $user->id)
            ->where('role', ForumMemberRole::ADMIN->value)
            ->whereHas('group', fn ($query) => $query->where('forum_id', $forumId))
            ->exists();
    }
}
