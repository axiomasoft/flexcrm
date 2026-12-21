<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Infrastructure\Persistence\Repositories;

use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexCrm\Modules\Sales\Application\Dtos\ReadQualificationInput;
use Illuminate\Database\Query\Builder;
use LogicException;

final readonly class ReadQualificationRepository
{
    public function __construct(private ScopedDatabasePort $database) {}

    /** @return array{rows: list<array<string, mixed>>, has_more: bool} */
    public function page(ReadQualificationInput $input): array
    {
        $query = $this->baseQuery()->orderBy('r.id', 'asc');

        if ($input->after !== null) {
            $query->where('r.id', '>', $input->after);
        }
        if ($input->status !== null) {
            $query->where('r.status', $input->status);
        }
        if ($input->intakeChannel !== null) {
            $query->where('r.intake_channel', $input->intakeChannel);
        }
        if ($input->ownerId !== null) {
            $query->where('r.owner_id', $input->ownerId);
        }
        if ($input->pipelineId !== null) {
            $query->where('r.pipeline_id', $input->pipelineId);
        }
        if ($input->stageId !== null) {
            $query->where('r.stage_id', $input->stageId);
        }
        if ($input->search !== null) {
            $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $input->search);
            $pattern = '%'.$escaped.'%';
            $query->where(static function (Builder $sub) use ($pattern): void {
                $sub->whereRaw("r.subject ILIKE ? ESCAPE '\\'", [$pattern])
                    ->orWhereRaw("r.requester_name ILIKE ? ESCAPE '\\'", [$pattern])
                    ->orWhereRaw("r.requester_company_name ILIKE ? ESCAPE '\\'", [$pattern]);
            });
        }

        $fetched = $query->limit($input->limit + 1)->get()
            ->map(fn (object $row): array => self::decode($row))
            ->all();

        $hasMore = count($fetched) > $input->limit;
        $rows = $hasMore ? array_slice($fetched, 0, $input->limit) : $fetched;

        return ['rows' => $rows, 'has_more' => $hasMore];
    }

    /**
     * @param list<string> $ids
     * @return array<string, array<string, mixed>>
     */
    public function findVisibleByIds(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $indexed = [];
        foreach ($this->baseQuery()->whereIn('r.id', $ids)->get() as $row) {
            $record = self::decode($row);
            $indexed[(string) $record['id']] = $record;
        }

        return $indexed;
    }

    /**
     * Resolves visible conversation records in the active company for `sourceRef` projection.
     *
     * @param list<string> $ids
     * @return array<string, array{id: string, channel_type: string, chatom_channel_id: ?string, status: string}>
     */
    public function visibleConversationsByIds(array $ids): array
    {
        $unique = array_values(array_unique(array_filter(
            $ids,
            static fn (mixed $v): bool => is_string($v) && $v !== '',
        )));
        if ($unique === []) {
            return [];
        }

        $rows = $this->database->connection()->table($this->table('conversations', 'crm_conversations'))->useWritePdo()
            ->where('company_id', $this->company())
            ->whereIn('id', $unique)
            ->get(['id', 'channel_type', 'chatom_channel_id', 'status']);

        $visible = [];
        foreach ($rows as $row) {
            $id = (string) $row->id;
            $visible[$id] = [
                'id' => $id,
                'channel_type' => (string) $row->channel_type,
                'chatom_channel_id' => $row->chatom_channel_id !== null ? (string) $row->chatom_channel_id : null,
                'status' => (string) $row->status,
            ];
        }

        return $visible;
    }

    /**
     * Resolves the resource facts used by conversation admission.  Company is
     * constrained before the caller evaluates the resource ACL, so a foreign
     * conversation is indistinguishable from a missing one.
     *
     * @param list<string> $ids
     * @return array<string, array<string, mixed>>
     */
    public function conversationFactsByIds(array $ids): array
    {
        $unique = array_values(array_unique(array_filter(
            $ids,
            static fn (mixed $v): bool => is_string($v) && $v !== '',
        )));
        if ($unique === []) {
            return [];
        }

        $facts = [];
        foreach ($this->database->connection()->table($this->table('conversations', 'crm_conversations'))->useWritePdo()
            ->where('company_id', $this->company())
            ->whereIn('id', $unique)
            ->get() as $row) {
            $facts[(string) $row->id] = [
                'company_id' => (string) $row->company_id,
                'owner_id' => $row->assigned_user_id !== null ? (string) $row->assigned_user_id : null,
                'department_id' => $row->queue_department_id !== null ? (string) $row->queue_department_id : null,
            ];
        }

        return $facts;
    }

    public function conversationIsVisible(string $conversationId): bool
    {
        return $this->database->connection()->table($this->table('conversations', 'crm_conversations'))->useWritePdo()
            ->where('company_id', $this->company())
            ->where('id', $conversationId)
            ->exists();
    }

    private function baseQuery(): Builder
    {
        $requests = $this->table('requests', 'crm_requests');
        $stages = $this->table('stages', 'crm_stages');

        return $this->database->connection()->table($requests.' as r')->useWritePdo()
            ->join($stages.' as s', 's.id', '=', 'r.stage_id')
            ->select(['r.*', 's.code as stage_code', 's.name as stage_name', 's.semantics as stage_semantics'])
            ->where('r.company_id', $this->company())
            ->whereNull('r.archived_at');
    }

    private function table(string $salesName, string $legacyName): string
    {
        $hasV2 = (bool) $this->database->connection()->scalar("SELECT pg_catalog.to_regclass('sales.stages') IS NOT NULL", [], false);

        return $hasV2 ? 'sales.'.$salesName : 'crm.'.$legacyName;
    }

    private function company(): string
    {
        return $this->database->scope()->scopeId ?? throw new LogicException('CRM qualification queue requires a company scope.');
    }

    /** @return array<string, mixed> */
    private static function decode(object $row): array
    {
        $result = (array) $row;
        foreach (['custom_fields', 'utm_jsonb', 'dedupe_hints_jsonb', 'enrichment_payload'] as $field) {
            if (isset($result[$field]) && is_string($result[$field])) {
                $result[$field] = json_decode($result[$field], true, flags: JSON_THROW_ON_ERROR);
            }
        }

        return $result;
    }
}
