<?php

declare(strict_types=1);

namespace Modules\Assistant\Tools;

use Modules\Assistant\Contracts\Tool;
use Modules\Assistant\DTO\ToolResult;
use Modules\Assistant\DTO\Viewer;
use Modules\Assistant\Support\Words;
use Modules\ClientRequest\Models\ClientRequest;
use Modules\RoleAndPermission\Enums\Permission;

class SearchClientRequestsTool implements Tool
{
    private const STATUSES = [
        ClientRequest::STATUS_DRAFT, ClientRequest::STATUS_PENDING,
        ClientRequest::STATUS_ACCEPTED, ClientRequest::STATUS_REJECTED,
    ];

    public function name(): string
    {
        return 'search_client_requests';
    }

    public function description(): string
    {
        return 'يرجع طلبات العملاء: عددها ورقم كل طلب والعميل والحالة. لا يستخدم لإجازات الموظفين.';
    }

    public function parameters(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'client_name' => ['type' => 'string', 'description' => 'اسم العميل أو جزء منه'],
                'number' => ['type' => 'string', 'description' => 'رقم الطلب'],
                'status' => ['type' => 'string', 'enum' => self::STATUSES, 'description' => 'draft = مسودة، pending = معلق، accepted = مقبول، rejected = مرفوض'],
            ],
            'required' => [],
        ];
    }

    public function rules(): array
    {
        return [
            'client_name' => ['nullable', 'string', 'max:100'],
            'number' => ['nullable', 'string', 'max:50'],
            'status' => ['nullable', 'in:'.implode(',', self::STATUSES)],
        ];
    }

    public function permissions(array $arguments): array
    {
        return [[Permission::CLIENT_REQUEST_LIST()]];
    }

    public function fields(): array
    {
        return ['number' => false, 'client' => false, 'type' => false, 'branch' => false, 'status' => false, 'date' => false];
    }

    public function heading(array $arguments, ToolResult $result): string
    {
        return __('assistant.heading.client_requests', ['total' => $result->total]);
    }

    public function line(array $row): string
    {
        return Words::join([
            $row['number'], $row['client'], $row['type'], $row['branch'],
            __("assistant.status.{$row['status']}"), $row['date'],
        ]);
    }

    public function run(array $arguments, Viewer $viewer): ToolResult
    {
        $userId = (string) $viewer->user->id;
        $query = ClientRequest::query()->where('company_id', $viewer->user->company_id);

        if ($viewer->branchIds !== null) {
            $query->where(fn ($visible) => $visible
                ->whereIn('branch_id', $viewer->branchIds)
                ->orWhere('created_by_user_id', $userId)
                ->orWhereHas('receiverEmployees', fn ($receivers) => $receivers->where('user_id', $userId)));
        }

        foreach (Words::patterns($arguments['client_name'] ?? null) as $word) {
            $query->whereHas('client', fn ($client) => $client->where('name', 'like', $word));
        }
        if (isset($arguments['number'])) {
            $query->where('serial_number', $arguments['number']);
        }
        if (isset($arguments['status'])) {
            $query->where('status_client_request', $arguments['status']);
        }
        $total = $query->count();

        $rows = $query
            ->setEagerLoads([])
            ->with(['client:id,name', 'clientRequestType', 'branch:id,name'])
            ->orderByDesc('created_at')
            ->limit(config('assistant.max_rows'))
            ->get()
            ->map(fn (ClientRequest $request) => [
                'number' => $request->serial_number,
                'client' => $request->client?->name,
                'type' => $request->clientRequestType?->name,
                'branch' => $request->branch?->name,
                'status' => $request->status_client_request,
                'date' => $request->created_at?->toDateString(),
            ])
            ->all();

        return new ToolResult($total, $rows, note: $viewer->branchIds === null ? null : 'own_branches');
    }
}
