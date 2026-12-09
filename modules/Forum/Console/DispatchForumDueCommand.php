<?php

declare(strict_types=1);

namespace Modules\Forum\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Modules\Company\CompanyCore\Models\Company;
use Modules\Forum\Services\ForumActionsService;

class DispatchForumDueCommand extends Command
{
    protected $signature = 'forum:dispatch-due';

    protected $description = 'Send scheduled forum messages and announcements, and fire due reminders.';

    public function handle(ForumActionsService $actions): int
    {
        $companyIds = Company::query()->pluck('id');

        foreach ($companyIds as $companyId) {
            $companyId = (string) $companyId;
            if ($companyId === '') {
                continue;
            }

            if (tenancy()->initialized) {
                tenancy()->end();
            }

            try {
                tenancy()->initialize($companyId);
                $actions->dispatchDue();
            } catch (\Throwable $exception) {
                Log::error('Forum due dispatch failed', [
                    'company_id' => $companyId,
                    'error' => $exception->getMessage(),
                ]);
            } finally {
                if (tenancy()->initialized) {
                    tenancy()->end();
                }
            }
        }

        return self::SUCCESS;
    }
}
