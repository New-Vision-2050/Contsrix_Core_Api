<?php

declare(strict_types=1);

namespace Modules\Forum\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Modules\NotificationSettings\Services\FirebaseNotificationService;
use Modules\User\Models\User;

class SendForumPushJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 3;

    public int $backoff = 30;

    /**
     * @param array<int, string> $userIds Other members only. The sender is already excluded.
     * @param array<string, string> $data FCM data payload (string values only)
     */
    public function __construct(
        public array $userIds,
        public string $title,
        public string $body,
        public array $data = [],
        public string $companyId = '',
    ) {}

    public function handle(): void
    {
        $startedTenancy = $this->beginTenancy();

        try {
            $ids = array_values(array_unique(array_filter(array_map(
                static fn ($id) => (string) $id,
                $this->userIds,
            ))));

            if ($ids === []) {
                return;
            }

            $users = User::query()
                ->whereIn('id', $ids)
                ->get(['id', 'fcm_token'])
                ->keyBy(fn (User $user) => (string) $user->id);

            $missingToken = [];

            foreach ($ids as $id) {
                $user = $users->get($id);

                if ($user === null || ! $user->fcm_token) {
                    $missingToken[] = $id;
                    continue;
                }

                try {
                    $sent = FirebaseNotificationService::send(
                        $user->fcm_token,
                        $this->title,
                        $this->body,
                        $this->data + ['user_id' => $id],
                    );

                    if (! $sent) {
                        Log::warning('Forum push notification was not accepted', [
                            'user_id' => $id,
                            'type' => $this->data['type'] ?? null,
                            'company_id' => $this->companyId,
                        ]);
                    }
                } catch (\Throwable $e) {
                    Log::error('Forum push notification failed', [
                        'user_id' => $id,
                        'type' => $this->data['type'] ?? null,
                        'error' => $e->getMessage(),
                    ]);
                }
            }

            if ($missingToken !== []) {
                Log::warning('Forum push skipped members with no device token', [
                    'user_ids' => $missingToken,
                    'type' => $this->data['type'] ?? null,
                    'company_id' => $this->companyId,
                ]);
            }
        } finally {
            if ($startedTenancy && tenancy()->initialized) {
                tenancy()->end();
            }
        }
    }

    private function beginTenancy(): bool
    {
        if ($this->companyId === '') {
            return false;
        }

        $current = tenancy()->initialized ? (string) tenant('id') : '';

        if ($current === $this->companyId) {
            return false;
        }

        if (tenancy()->initialized) {
            tenancy()->end();
        }

        tenancy()->initialize($this->companyId);

        return true;
    }
}
