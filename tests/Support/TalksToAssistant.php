<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Modules\Company\CompanyCore\Models\Company;
use Modules\User\Models\User;

/**
 * Both sides of the assistant: the dashboard of $actor, and the service that runs the model.
 *
 * @property Company $company
 * @property User $actor
 */
trait TalksToAssistant
{
    /** @param  list<string>  $writes */
    private function switchOnAssistant(array $writes): void
    {
        config([
            'assistant.enabled' => true, 'assistant.companies' => ['*'], 'assistant.service_secret' => 'test-secret',
            'assistant.provider' => 'local', 'assistant.daily_turns_per_user' => 5, 'assistant.writes' => $writes,
        ]);
    }

    private function dashboard(): static
    {
        return $this->actingAs($this->actor->fresh(), 'api')->withHeaders(['X-Tenant' => (string) $this->company->id]);
    }

    private function send(string $text): TestResponse
    {
        return $this->dashboard()->postJson('/api/v1/assistant/messages', ['text' => $text]);
    }

    /** The assistant service: no login, only the turn token and the shared secret. */
    private function service(string $token): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeaders(['X-Assistant-Turn' => $token, 'X-Assistant-Secret' => 'test-secret']);
    }

    /** @param array<string, mixed> $arguments */
    private function tool(string $token, string $name, array $arguments): TestResponse
    {
        return $this->service($token)->postJson("/api/v1/assistant/turn/tools/{$name}", ['arguments' => $arguments]);
    }

    private function finish(string $token): void
    {
        $this->service($token)->postJson('/api/v1/assistant/turn/finish', ['status' => 'done'])->assertOk();
    }

    private function branchOf(User $user): string
    {
        return (string) DB::table('user_professional_datas')->where('user_id', $user->id)->value('branch_id');
    }

    /** Names the employee and puts them in a branch, their own one if none is given. */
    private function named(User $user, string $name, ?string $branchId = null): User
    {
        $branchId ??= (string) $user->management_hierarchy_id;
        DB::table('users')->where('id', $user->id)->update(['name' => $name]);
        DB::table('user_professional_datas')->insert([
            'id' => (string) Str::uuid(), 'company_id' => $user->company_id, 'global_id' => $user->global_company_user_id,
            'user_id' => $user->id, 'branch_id' => $branchId, 'management_id' => $branchId,
        ]);

        return $user;
    }
}
