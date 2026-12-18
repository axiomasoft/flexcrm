<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Notifications\Infrastructure\Repositories;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\Notifications\Application\Dtos\ReadActionInboxInput;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use stdClass;

final class ReadActionInboxRepository
{
    private const array COLUMNS = ['id', 'category', 'urgency', 'is_mandatory_immediate', 'item_count', 'coalescing_key', 'payload_json', 'read_at', 'created_at'];
    private const int PAGE_SIZE = 50;

    public function page(Connection $db, ScopeContext $scope, ReadActionInboxInput $input): array
    {
        $query = $this->recipient($db, $scope)->useWritePdo();
        if ($input->source !== null) {
            $query->whereRaw("(CASE WHEN jsonb_typeof(payload_json->'source') = 'string' THEN payload_json->>'source' WHEN payload_json->'task_id' IS NOT NULL THEN 'tasks' END) = ?", [$input->source]);
        }
        if ($input->category !== null) {
            $query->where('category', $input->category);
        }

        $unread = (clone $query)->whereNull('read_at')->count();
        if ($input->unreadOnly) {
            $query->whereNull('read_at');
        }
        if ($input->before !== null) {
            $query->where('id', '<', $input->before);
        }
        $rows = $query->orderByDesc('id')->limit(self::PAGE_SIZE + 1)->get(self::COLUMNS)->all();
        $next = null;
        if (count($rows) > self::PAGE_SIZE) {
            array_pop($rows);
            $next = end($rows)->id;
        }

        return ['items' => $rows, 'next_cursor' => $next, 'unread_count' => $unread];
    }

    public function entry(Connection $db, ScopeContext $scope, string $id): ?stdClass
    {
        return $this->recipient($db, $scope)->useWritePdo()->where('id', $id)->first(self::COLUMNS);
    }

    public function markRead(Connection $db, ScopeContext $scope, ?string $id): ?int
    {
        $query = $this->recipient($db, $scope)->useWritePdo();
        if ($id !== null) {
            $query->where('id', $id);
        }

        $updated = (clone $query)->whereNull('read_at')->update(['read_at' => $db->raw('pg_catalog.clock_timestamp()')]);

        return $id !== null && $updated === 0 && !$query->exists() ? null : $updated;
    }

    private function recipient(Connection $db, ScopeContext $scope): Builder
    {
        return $db->table('notifications.ntf_notifications')->where([
            'account_id' => $scope->accountId,
            'company_id' => $scope->scopeId,
            'recipient_id' => $scope->actorId,
        ]);
    }
}
