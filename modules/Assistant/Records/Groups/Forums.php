<?php

declare(strict_types=1);

namespace Modules\Assistant\Records\Groups;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Modules\Assistant\DTO\Viewer;
use Modules\Assistant\Exceptions\NotReady;
use Modules\Assistant\Records\Field;
use Modules\Assistant\Records\Lookup;
use Modules\Assistant\Records\Lookups;
use Modules\Assistant\Records\Record;
use Modules\Forum\Enums\ForumSendPermission;
use Modules\Forum\Enums\ForumStatus;
use Modules\Forum\Models\Forum;
use Modules\Forum\Models\ForumAnnouncement;
use Modules\Forum\Models\ForumGroup;
use Modules\Forum\Services\ForumAccessService;
use Modules\RoleAndPermission\Enums\Permission;

class Forums
{
    public function __construct(private readonly Lookups $lookups, private readonly ForumAccessService $access) {}

    /** @return list<Record> */
    public function records(): array
    {
        // Only its admins publish in a forum.
        $publishesIn = fn (Viewer $viewer) => $this->forums($viewer)->whereIn('forums.id', $this->access->publishingForumIds($viewer->user));
        $flags = ['show_name_in_chat', 'allow_images', 'allow_voice', 'allow_files', 'allow_reactions', 'allow_forward', 'allow_polls'];

        return [
            new Record('forum', ['add' => 'POST forum/forums', 'edit' => 'POST forum/forums/{id}'], $this->forums(...), [
                Field::text('name'),
                Field::text('description'),
                Field::text('details'),
                Field::choice('visibility', ['company', 'scoped'], default: 'company'),
                Field::lookups('branches', $this->lookups->branches(), 'branch_ids', fn (Forum $forum) => $forum->branch_ids),
                Field::choice('publishing', ['draft', 'published'], 'status', 'draft', fn (Forum $forum) => [
                    ForumStatus::ACTIVE->value => 'published', ForumStatus::DRAFT->value => 'draft',
                ][$forum->status->value] ?? null),
                // A published one needs an admin: the one who adds it.
                Field::silent('admins', fn () => [], fn (array $params) => $params['status'] === 'published' ? [['user_id' => (string) auth()->id()]] : null),
            ], savesPart: true, guard: $this->guardForum(...)),
            new Record('forum_group', Record::routes('forum/forums/{forum_id}/groups', 'POST'), fn (Viewer $viewer) => ForumGroup::query()
                ->whereIn('forum_id', $this->forums($viewer)->select('forums.id')), [
                    Field::text('name'),
                    Field::lookup('forum', new Lookup($this->forums(...)))->onlyTo('add'),
                    Field::text('description'),
                    Field::text('category'),
                    Field::choice('who_sends', array_diff(array_column(ForumSendPermission::cases(), 'value'), ['specific_members']), 'send_permission', 'all_members'),
                    ...array_map(fn (string $flag) => Field::yesNo($flag, default: true), $flags),
                ], savesPart: true, permissions: ['add' => [Permission::FORUM_GROUP_CREATE()], 'edit' => [Permission::FORUM_GROUP_UPDATE()]]),
            // A scheduled one has its own steps.
            new Record('forum_announcement', Record::routes('forum/forums/{forum_id}/announcements', 'POST'), fn (Viewer $viewer) => ForumAnnouncement::query()
                ->whereIn('forum_id', $publishesIn($viewer)->select('forums.id'))->whereIn('status', ['draft', 'published']), [
                    Field::text('title')->needed(),
                    Field::text('body'),
                    Field::lookup('forum', new Lookup($publishesIn))->onlyTo('add'),
                    Field::choice('publishing', ['draft', 'published'], 'status', 'published'),
                    Field::yesNo('notify', default: true),
                    Field::yesNo('requires_ack', default: false)->onlyTo('add'),
                ], title: fn (ForumAnnouncement $announcement) => $announcement->title ?? mb_strimwidth((string) $announcement->body, 0, 60, '…'), permissions: [
                    'add' => [Permission::FORUM_ANNOUNCEMENT_CREATE()],
                    'edit' => [Permission::FORUM_ANNOUNCEMENT_UPDATE()],
                    'delete' => [Permission::FORUM_ANNOUNCEMENT_DELETE()],
                ], guard: fn (string $action, ?Model $announcement, array $params) => $action !== 'delete' && $params['status'] === 'published' && $params['notify']
                    ? __('assistant_records.warning.announcement') : null),
        ];
    }

    /** Who manages forums sees them all, and the others see what the forums screen shows them. */
    private function forums(Viewer $viewer): Builder
    {
        $user = $viewer->user;
        $query = Forum::query()->where('forums.company_id', $user->company_id)->where('status', '!=', ForumStatus::ARCHIVED->value);

        return $this->access->allows($user, Permission::FORUM_UPDATE())
            ? $query
            : $query->whereIn('forums.id', (clone $query)->get()->filter(fn (Forum $forum) => $this->access->canSeeForum($user, $forum))->modelKeys());
    }

    /**
     * @param  array<string, mixed>  $params
     * @param  list<string>  $changed
     */
    private function guardForum(string $action, ?Model $forum, array $params, array $changed): ?string
    {
        if ($action === 'edit' && in_array('status', $changed, true) && $params['status'] === 'draft') {
            throw new NotReady(__('assistant_records.stays_published'));
        }

        return null;
    }
}
