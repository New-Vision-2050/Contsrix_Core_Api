<?php

declare(strict_types=1);

namespace Modules\Forum\Tests\Feature;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Modules\Forum\Enums\ForumMessageType;
use Modules\Forum\Events\ForumAnnouncementPublished;
use Modules\Forum\Events\ForumGroupActivity;
use Modules\Forum\Events\ForumListChanged;
use Modules\Forum\Events\ForumMembershipChanged;
use Modules\Forum\Events\ForumMessageCreated;
use Modules\Forum\Events\ForumMessageDeleted;
use Modules\Forum\Events\ForumMessageReacted;
use Modules\Forum\Events\ForumMessageUpdated;
use Modules\Forum\Mail\ForumMessageMail;
use Modules\Forum\Models\Forum;
use Modules\Forum\Models\ForumGroup;
use Modules\Forum\Models\ForumGroupMember;
use Modules\Forum\Models\ForumMember;
use Modules\Forum\Models\ForumMessage;
use Modules\Forum\Models\ForumPollVote;
use Modules\Forum\Presenters\ForumPresenter;
use Modules\Forum\Services\ForumActionsService;
use Modules\Forum\Services\ForumAnnouncementService;
use Modules\Forum\Services\ForumGroupService;
use Modules\Forum\Services\ForumMessageService;
use Modules\User\Models\User;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;
use Illuminate\Validation\ValidationException;

class ForumWorkActionsTest extends TestCase
{
    private string $companyId;

    private User $admin;

    private User $member;

    private Forum $forum;

    private ForumGroup $group;

    private ForumMessageService $messages;

    private ForumAnnouncementService $announcements;

    private ForumActionsService $actions;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('database.default', 'sqlite');
        config()->set('database.connections.sqlite', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
            'foreign_key_constraints' => true,
        ]);
        DB::purge('sqlite');
        DB::reconnect('sqlite');
        Schema::connection('sqlite')->enableForeignKeyConstraints();

        $this->migrate();
        Event::fake([
            ForumAnnouncementPublished::class,
            ForumGroupActivity::class,
            ForumListChanged::class,
            ForumMembershipChanged::class,
            ForumMessageCreated::class,
            ForumMessageDeleted::class,
            ForumMessageReacted::class,
            ForumMessageUpdated::class,
        ]);
        Mail::fake();
        Queue::fake();

        $this->companyId = (string) Str::uuid();
        $this->admin = $this->user('عمرو');
        $this->member = $this->user('سعد');
        $this->forum = Forum::query()->create([
            'company_id' => $this->companyId,
            'name' => 'المنتدى',
            'visibility' => 'company',
            'status' => 'active',
            'created_by' => $this->admin->id,
        ]);
        $this->group = ForumGroup::query()->create([
            'company_id' => $this->companyId,
            'forum_id' => $this->forum->id,
            'name' => 'الموقع',
            'send_permission' => 'all_members',
            'allow_polls' => true,
            'max_pins' => 1,
            'status' => 'active',
            'created_by' => $this->admin->id,
        ]);
        foreach ([$this->admin, $this->member] as $index => $user) {
            ForumGroupMember::query()->create([
                'group_id' => $this->group->id,
                'user_id' => $user->id,
                'role' => $index === 0 ? 'admin' : 'member',
                'can_send' => true,
            ]);
        }

        $this->messages = app(ForumMessageService::class);
        $this->announcements = app(ForumAnnouncementService::class);
        $this->actions = app(ForumActionsService::class);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_adding_members_keeps_the_current_list_and_opens_the_forum(): void
    {
        $newcomer = $this->user('شادي');
        $groups = app(ForumGroupService::class);

        $groups->addMembers($this->group, [$newcomer->id, $this->member->id], $this->admin);

        $memberIds = ForumGroupMember::query()->where('group_id', $this->group->id)->pluck('user_id')->map(fn ($id) => (string) $id)->all();
        $this->assertEqualsCanonicalizing(
            [(string) $this->admin->id, (string) $this->member->id, (string) $newcomer->id],
            $memberIds,
        );
        $this->assertTrue(ForumMember::query()->where('forum_id', $this->forum->id)->where('user_id', $newcomer->id)->exists());
        $joined = ForumGroupMember::query()->where('user_id', $newcomer->id)->first();
        $this->assertSame('member', $joined->role instanceof \Modules\Forum\Enums\ForumMemberRole ? $joined->role->value : $joined->role);

        Event::assertDispatched(ForumMembershipChanged::class, function (ForumMembershipChanged $event) use ($newcomer) {
            return $event->change === 'joined' && in_array((string) $newcomer->id, $event->userIds, true);
        });
    }

    public function test_unknown_member_is_rejected_without_changing_the_group(): void
    {
        $before = ForumGroupMember::query()->where('group_id', $this->group->id)->count();

        try {
            app(ForumGroupService::class)->addMembers($this->group, [(string) Str::uuid()], $this->admin);
            $this->fail('Unknown employees should be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('user_ids', $exception->errors());
        }

        $this->assertSame($before, ForumGroupMember::query()->where('group_id', $this->group->id)->count());
    }

    public function test_renaming_the_group_tells_members_to_refresh_the_header(): void
    {
        app(ForumGroupService::class)->update($this->group, ['name' => 'ادارة الموارد البشرية'], null, $this->admin);

        $this->assertSame('ادارة الموارد البشرية', $this->group->fresh()->name);
        Event::assertDispatched(ForumMembershipChanged::class, function (ForumMembershipChanged $event) {
            return $event->change === 'updated'
                && $event->groupId === (string) $this->group->id
                && in_array((string) $this->member->id, $event->userIds, true);
        });
    }

    public function test_poll_accepts_one_vote_and_switching_replaces_it(): void
    {
        $message = $this->messages->send(
            $this->group,
            $this->admin,
            ForumMessageType::POLL,
            'موعد الاجتماع؟',
            [],
            null,
            null,
            [],
            null,
            ['٩', '١٠'],
        );

        $payload = ForumPresenter::message($message);
        $this->assertSame('poll', $payload['type']);
        $this->assertCount(2, $payload['poll']['options']);

        $first = $payload['poll']['options'][0]['id'];
        $second = $payload['poll']['options'][1]['id'];

        $this->messages->vote($this->group, $message, $this->member, $first);
        $this->messages->vote($this->group, $message, $this->member, $second);

        $this->assertSame(1, ForumPollVote::query()->where('user_id', $this->member->id)->count());
        $voted = ForumPresenter::message($message->fresh(['poll.options', 'poll.votes']));
        $this->assertSame(1, $voted['poll']['total']);
        $this->assertSame([(string) $this->member->id], $voted['poll']['options'][1]['user_ids']);
    }

    public function test_reaction_updates_the_chat_without_a_notification(): void
    {
        $message = $this->text('تمام');
        Event::fake([
            ForumAnnouncementPublished::class,
            ForumGroupActivity::class,
            ForumListChanged::class,
            ForumMembershipChanged::class,
            ForumMessageCreated::class,
            ForumMessageDeleted::class,
            ForumMessageReacted::class,
            ForumMessageUpdated::class,
        ]);

        $this->messages->toggleReaction($this->group, $message, $this->member, '👍');

        Event::assertDispatched(ForumMessageReacted::class, function (ForumMessageReacted $event) use ($message) {
            return $event->message['id'] === $message->id
                && ($event->message['reactions'][0]['emoji'] ?? null) === '👍';
        });
        Event::assertNotDispatched(ForumMessageUpdated::class);
        Event::assertNotDispatched(ForumGroupActivity::class);
    }

    public function test_polls_can_be_turned_off(): void
    {
        $this->group->update(['allow_polls' => false]);

        $this->expectException(HttpException::class);
        $this->messages->send(
            $this->group->fresh(),
            $this->admin,
            ForumMessageType::POLL,
            'سؤال',
            [],
            null,
            null,
            [],
            null,
            ['أ', 'ب'],
        );
    }

    public function test_pin_stops_at_the_group_limit(): void
    {
        $first = $this->text('الأولى');
        $second = $this->text('الثانية');

        $pinned = $this->messages->pin($this->group, $first, $this->admin);
        $this->assertNotNull($pinned->pinned_at);
        $this->assertCount(1, $this->messages->pins($this->group));

        try {
            $this->messages->pin($this->group, $second, $this->member);
            $this->fail('A member was able to pin.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }

        try {
            $this->messages->pin($this->group, $second, $this->admin);
            $this->fail('The pin limit was ignored.');
        } catch (HttpException $exception) {
            $this->assertSame(422, $exception->getStatusCode());
        }
    }

    public function test_scheduled_message_stays_hidden_until_it_is_due(): void
    {
        Carbon::setTestNow('2026-12-09 12:00:00');
        $message = $this->messages->send(
            $this->group,
            $this->admin,
            ForumMessageType::TEXT,
            'بكرة',
            [],
            null,
            null,
            [],
            Carbon::parse('2026-12-09 13:00:00'),
        );

        $this->assertNull($message->dispatched_at);
        $this->assertSame([], $this->messages->list($this->group, null, 20)['messages']->all());
        $this->assertCount(1, $this->messages->scheduled($this->group, $this->admin));

        Carbon::setTestNow('2026-12-09 13:01:00');
        $this->actions->dispatchDue();

        $released = $message->fresh();
        $this->assertNotNull($released->dispatched_at);
        $this->assertCount(1, $this->messages->list($this->group, null, 20)['messages']);
        $this->assertSame([], $this->messages->scheduled($this->group, $this->admin)->all());
    }

    public function test_task_is_assigned_and_completed_by_the_assignee(): void
    {
        $message = $this->text('ابعت الملف');
        $task = $this->actions->createTask(
            $this->group,
            $this->admin,
            'ابعت ملف الموقع',
            'من الشات',
            (string) $this->member->id,
            [(string) $message->id],
            '2026-12-10 09:00:00',
        );

        $this->assertSame('open', $task['status']);
        $this->assertSame((string) $this->member->id, $task['assignee']['id']);
        $this->assertSame([(string) $message->id], $task['message_ids']);

        $done = $this->actions->completeTask(
            $this->group,
            \Modules\Forum\Models\ForumTask::query()->findOrFail($task['id']),
            $this->member,
        );
        $this->assertSame('done', $done['status']);
        $this->assertNotNull($done['completed_at']);
    }

    public function test_reminder_is_sent_when_it_is_due(): void
    {
        Carbon::setTestNow('2026-12-09 12:00:00');
        $message = $this->text('فكرني');
        $reminder = $this->actions->remind(
            $this->group,
            $message,
            $this->admin,
            (string) $this->member->id,
            '2026-12-09 12:30:00',
        );

        Carbon::setTestNow('2026-12-09 12:31:00');
        $this->actions->dispatchDue();

        $stored = \Modules\Forum\Models\ForumMessageReminder::query()->findOrFail($reminder['id']);
        $this->assertNotNull($stored->sent_at);
    }

    public function test_minutes_can_be_emailed_and_downloaded(): void
    {
        $message = $this->text('تم الاتفاق');
        $emailed = $this->actions->minutes(
            $this->group,
            $this->admin,
            'محضر',
            'ملخص',
            [(string) $message->id],
            [],
            'email',
        );

        $this->assertSame('محضر', $emailed['subject']);
        Mail::assertSent(ForumMessageMail::class, function (ForumMessageMail $mail) {
            return $mail->subjectLine === 'محضر' && $mail->hasTo($this->admin->email);
        });

        $pdf = $this->actions->minutes(
            $this->group,
            $this->admin,
            'محضر',
            'ملخص',
            [(string) $message->id],
            [],
            'download',
        );
        $this->assertIsString($pdf);
        $this->assertStringStartsWith('%PDF', $pdf);
    }

    public function test_announcement_ack_is_only_for_the_requested_people(): void
    {
        $announcement = $this->announcements->publish(
            $this->admin,
            'تعميم',
            'اقرأ هذا',
            [],
            (string) $this->forum->id,
            'published',
            false,
            true,
            false,
            [(string) $this->member->id],
        );

        $this->assertSame([(string) $this->member->id], array_map('strval', $announcement->ack_user_ids));

        try {
            $this->announcements->acknowledge($announcement, $this->admin);
            $this->fail('The author was allowed to acknowledge.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }

        $this->announcements->acknowledge($announcement, $this->member);
        $acks = $this->announcements->acks($announcement->fresh(), $this->admin);
        $this->assertSame(1, $acks['ack_count']);
        $this->assertSame([], $acks['pending']);
        $this->assertSame((string) $this->member->id, $acks['acked'][0]['id']);
    }

    public function test_scheduled_announcement_can_be_cancelled_before_it_sends(): void
    {
        Carbon::setTestNow('2026-12-09 12:00:00');
        $announcement = $this->announcements->publish(
            $this->admin,
            'لاحق',
            'يتبعت بعدين',
            [],
            (string) $this->forum->id,
            'published',
            true,
            false,
            false,
            [],
            Carbon::parse('2026-12-09 18:00:00'),
        );

        $this->assertSame('scheduled', $announcement->status);
        $this->assertSame(0, DB::table('forum_announcement_reads')->where('announcement_id', $announcement->id)->count());

        $cancelled = $this->announcements->cancelSchedule($announcement, $this->admin);
        $this->assertSame('cancelled', $cancelled->status);

        Carbon::setTestNow('2026-12-09 18:05:00');
        $this->actions->dispatchDue();
        $this->assertSame('cancelled', $announcement->fresh()->status);
        $this->assertNull($announcement->fresh()->dispatched_at);
    }

    private function text(string $body): ForumMessage
    {
        return $this->messages->send(
            $this->group,
            $this->admin,
            ForumMessageType::TEXT,
            $body,
            [],
            null,
        );
    }

    private function user(string $name): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert([
            'id' => $id,
            'company_id' => $this->companyId,
            'name' => $name,
            'email' => $name . '@example.com',
            'password' => 'secret',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return User::query()->findOrFail($id);
    }

    private function migrate(): void
    {
        $permission = require base_path('modules/RoleAndPermission/Database/Migrations/2025_01_29_081428_create_permission_tables.php');
        $permission->up();

        Schema::create('translations', function ($table) {
            $table->id();
            $table->uuidMorphs('translatable');
            $table->string('locale')->nullable();
            $table->string('field')->nullable();
            $table->text('content')->nullable();
            $table->timestamps();
        });

        Schema::create('users', function ($table) {
            $table->uuid('id')->primary();
            $table->uuid('company_id')->nullable();
            $table->string('name');
            $table->string('email')->nullable();
            $table->string('password')->nullable();
            $table->string('fcm_token')->nullable();
            $table->uuid('global_company_user_id')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });

        Schema::create('media', function ($table) {
            $table->id();
            $table->string('model_type');
            $table->uuid('model_id');
            $table->uuid('uuid')->nullable();
            $table->string('collection_name')->nullable();
            $table->string('name')->nullable();
            $table->string('file_name')->nullable();
            $table->string('mime_type')->nullable();
            $table->string('disk')->nullable();
            $table->string('conversions_disk')->nullable();
            $table->unsignedBigInteger('size')->nullable();
            $table->json('manipulations')->nullable();
            $table->json('custom_properties')->nullable();
            $table->json('generated_conversions')->nullable();
            $table->json('responsive_images')->nullable();
            $table->unsignedInteger('order_column')->nullable();
            $table->timestamps();
        });

        Schema::create('forums', function ($table) {
            $table->uuid('id')->primary();
            $table->uuid('company_id')->nullable();
            $table->string('name');
            $table->text('description')->nullable();
            $table->text('details')->nullable();
            $table->string('visibility')->nullable();
            $table->json('branch_ids')->nullable();
            $table->json('project_ids')->nullable();
            $table->string('status')->nullable();
            $table->uuid('created_by')->nullable();
            $table->timestamp('archived_at')->nullable();
            $table->timestamps();
        });

        Schema::create('forum_admins', function ($table) {
            $table->uuid('id')->primary();
            $table->uuid('forum_id');
            $table->uuid('user_id');
            $table->boolean('can_manage_groups')->default(false);
            $table->boolean('can_publish_announcements')->default(false);
            $table->timestamps();
        });

        Schema::create('forum_members', function ($table) {
            $table->uuid('id')->primary();
            $table->uuid('forum_id');
            $table->uuid('user_id');
            $table->timestamps();
            $table->unique(['forum_id', 'user_id']);
        });

        Schema::create('forum_groups', function ($table) {
            $table->uuid('id')->primary();
            $table->uuid('company_id')->nullable();
            $table->uuid('forum_id')->nullable();
            $table->string('name');
            $table->text('description')->nullable();
            $table->string('status')->nullable();
            $table->string('category')->nullable();
            $table->boolean('show_name_in_chat')->default(true);
            $table->string('send_permission')->default('all_members');
            $table->boolean('allow_images')->default(true);
            $table->boolean('allow_voice')->default(true);
            $table->boolean('allow_files')->default(true);
            $table->boolean('allow_reactions')->default(true);
            $table->boolean('allow_forward')->default(true);
            $table->boolean('allow_polls')->default(true);
            $table->unsignedTinyInteger('max_pins')->default(3);
            $table->uuid('created_by')->nullable();
            $table->timestamps();
        });

        Schema::create('forum_group_members', function ($table) {
            $table->uuid('id')->primary();
            $table->uuid('group_id');
            $table->uuid('user_id');
            $table->string('role')->default('member');
            $table->boolean('can_send')->default(true);
            $table->timestamp('last_read_at')->nullable();
            $table->timestamps();
        });

        Schema::create('forum_messages', function ($table) {
            $table->uuid('id')->primary();
            $table->uuid('company_id')->nullable();
            $table->uuid('group_id');
            $table->uuid('sender_id');
            $table->uuid('reply_to_id')->nullable();
            $table->string('type')->default('text');
            $table->text('body')->nullable();
            $table->string('forwarded_from_name')->nullable();
            $table->string('forwarded_from_group')->nullable();
            $table->json('mentions')->nullable();
            $table->unsignedInteger('duration_seconds')->nullable();
            $table->timestamp('edited_at')->nullable();
            $table->timestamp('deleted_at')->nullable();
            $table->timestamp('pinned_at')->nullable();
            $table->uuid('pinned_by')->nullable();
            $table->timestamp('scheduled_for')->nullable();
            $table->timestamp('dispatched_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();
        });

        Schema::create('forum_message_reactions', function ($table) {
            $table->uuid('id')->primary();
            $table->uuid('message_id');
            $table->uuid('user_id');
            $table->string('emoji');
            $table->timestamps();
        });

        Schema::create('forum_polls', function ($table) {
            $table->uuid('id')->primary();
            $table->uuid('company_id')->nullable();
            $table->uuid('message_id')->unique();
            $table->timestamp('closes_at')->nullable();
            $table->timestamps();
        });

        Schema::create('forum_poll_options', function ($table) {
            $table->uuid('id')->primary();
            $table->uuid('poll_id');
            $table->string('label');
            $table->unsignedTinyInteger('position')->default(0);
            $table->timestamps();
        });

        Schema::create('forum_poll_votes', function ($table) {
            $table->uuid('id')->primary();
            $table->uuid('poll_id');
            $table->uuid('option_id');
            $table->uuid('user_id');
            $table->timestamps();
            $table->unique(['poll_id', 'user_id']);
        });

        Schema::create('forum_tasks', function ($table) {
            $table->uuid('id')->primary();
            $table->uuid('company_id')->nullable();
            $table->uuid('group_id');
            $table->uuid('created_by');
            $table->uuid('assignee_id');
            $table->string('title');
            $table->text('body')->nullable();
            $table->json('message_ids');
            $table->timestamp('due_at')->nullable();
            $table->string('status')->default('open');
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
        });

        Schema::create('forum_message_reminders', function ($table) {
            $table->uuid('id')->primary();
            $table->uuid('company_id')->nullable();
            $table->uuid('group_id');
            $table->uuid('message_id');
            $table->uuid('created_by');
            $table->uuid('user_id');
            $table->timestamp('remind_at');
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();
        });

        Schema::create('forum_announcements', function ($table) {
            $table->uuid('id')->primary();
            $table->uuid('company_id')->nullable();
            $table->uuid('forum_id')->nullable();
            $table->string('title')->nullable();
            $table->text('body');
            $table->string('status')->default('published');
            $table->boolean('notify')->default(true);
            $table->boolean('requires_ack')->default(false);
            $table->json('ack_user_ids')->nullable();
            $table->timestamp('scheduled_for')->nullable();
            $table->timestamp('dispatched_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->uuid('created_by')->nullable();
            $table->timestamps();
        });

        Schema::create('forum_announcement_reads', function ($table) {
            $table->uuid('announcement_id');
            $table->uuid('user_id');
            $table->timestamp('read_at')->nullable();
            $table->primary(['announcement_id', 'user_id']);
        });

        Schema::create('forum_announcement_acks', function ($table) {
            $table->uuid('announcement_id');
            $table->uuid('user_id');
            $table->timestamp('acknowledged_at')->nullable();
            $table->primary(['announcement_id', 'user_id']);
        });

        Schema::create('forum_activity_logs', function ($table) {
            $table->uuid('id')->primary();
            $table->uuid('company_id')->nullable();
            $table->uuid('forum_id')->nullable();
            $table->uuid('actor_id')->nullable();
            $table->string('action');
            $table->string('target_type')->nullable();
            $table->uuid('target_id')->nullable();
            $table->string('target_label')->nullable();
            $table->json('before')->nullable();
            $table->json('after')->nullable();
            $table->timestamps();
        });
    }
}
