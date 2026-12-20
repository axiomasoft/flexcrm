<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Infrastructure\Persistence\Repositories;

use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexCrm\Modules\Sales\Application\Stage\Ports\SalesRecordRepository;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Sales\Domain\Problems\SalesProblems;
use FlexCrm\Modules\Sales\Domain\Stage\SalesEntity;
use Illuminate\Database\Query\Builder;
use LogicException;

final readonly class PgSalesRecordRepository implements SalesRecordRepository
{
    public function __construct(private ScopedDatabasePort $database) {}

    public function find(SalesEntity $entity, string $id, bool $lock = false, bool $includeArchived = false): array
    {
        $query = $this->record($entity, $id);
        if (!$includeArchived) {
            $query->whereNull('archived_at');
        }
        if ($lock) {
            $query->lockForUpdate();
        }

        return $this->decode($query->first());
    }

    public function findVisible(SalesEntity $entity, string $id): array
    {
        return $this->decode($this->salesQuery($entity)->where('id', $id)->whereNull('archived_at')->first());
    }

    public function findVisibleByIds(SalesEntity $entity, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $indexed = [];
        foreach ($this->salesQuery($entity)->whereIn('id', $ids)->whereNull('archived_at')->get() as $row) {
            $record = $this->decode($row);
            $indexed[(string) $record['id']] = $record;
        }

        return $indexed;
    }

    public function page(SalesEntity $entity, ?string $after): array
    {
        $query = $this->salesQuery($entity)->whereNull('archived_at')->orderBy('id')->limit(50);
        if ($after !== null) {
            $query->where('id', '>', $after);
        }

        return $query->get()->map(fn (object $row): array => $this->decode($row))->all();
    }

    public function stage(SalesEntity $entity, string $id): array
    {
        return $this->decode($this->stagesFor($entity)->where('s.id', $id)->first());
    }

    public function initialStage(SalesEntity $entity, ?string $pipelineId): array
    {
        $query = $this->stagesFor($entity)->where('s.semantics', 'open');
        $pipelineId === null ? $query->where('p.is_default', true) : $query->where('p.id', $pipelineId);

        return $this->decode($query->orderByRaw('p.company_id IS NULL')->orderByRaw("p.entity_type = 'both'")
            ->orderBy('p.id')->orderBy('s.sort_order')->orderBy('s.id')->first());
    }

    public function isNextOpenStage(array $from, array $to): bool
    {
        $next = $this->database->connection()->table($this->table('stages', 'crm_stages'))->useWritePdo()
            ->where('pipeline_id', $from['pipeline_id'])->where('semantics', 'open')->whereNull('archived_at')
            ->whereRaw('(sort_order, id) > (?, ?::uuid)', [$from['sort_order'], $from['id']])
            ->orderBy('sort_order')->orderBy('id')->value('id');

        return $next === $to['id'];
    }

    public function assertReason(SalesEntity $entity, string $reasonId): void
    {
        if (!$this->database->connection()->table($this->table('lost_reasons', 'crm_lost_reasons'))->where('id', $reasonId)
            ->where(fn (Builder $q) => $q->where('company_id', $this->company())->orWhereNull('company_id'))
            ->whereIn('entity_scope', ['all', $entity->value])->where('is_active', true)->whereNull('archived_at')->exists()) {
            throw SalesProblems::fromCode('invalid_stage_reason', 422, 'The specified reason is unavailable.');
        }
    }

    public function insert(SalesEntity $entity, array $fields): array
    {
        $id = $this->database->connection()->table($this->entityTable($entity))->insertGetId(
            ['company_id' => $this->company()] + $this->encode($fields),
        );

        return $this->find($entity, (string) $id);
    }

    public function change(SalesEntity $entity, string $id, array $fields, bool $archive = false): array
    {
        $db = $this->database->connection();
        $fields['version'] = $db->raw('version + 1');
        $fields['updated_at'] = $db->raw('pg_catalog.clock_timestamp()');
        if ($archive) {
            $fields['archived_at'] = $db->raw('pg_catalog.clock_timestamp()');
        }
        if ($this->record($entity, $id)->whereNull('archived_at')->update($fields) !== 1) {
            throw SalesProblems::fromCode('stale_version', 409, 'The CRM record changed. Refresh and retry.');
        }

        return $this->find($entity, $id, includeArchived: $archive);
    }

    public function updateStage(SalesEntity $entity, string $id, array $fields): array
    {
        $db = $this->database->connection();
        $fields['version'] = $db->raw('version + 1');
        $fields['updated_at'] = $db->raw('pg_catalog.clock_timestamp()');
        if (isset($fields['converted_by'])) {
            $fields['converted_at'] = $db->raw('pg_catalog.clock_timestamp()');
        }
        if ($entity === SalesEntity::Deal) {
            $fields['stage_entered_at'] = $db->raw('pg_catalog.clock_timestamp()');
            $fields['closed_at'] = $fields['status'] === 'open' ? null : $db->raw('pg_catalog.clock_timestamp()');
        }
        if ($this->record($entity, $id)->update($fields) !== 1) {
            throw SalesProblems::fromCode('stale_version', 409, 'The record changed during the transition.');
        }

        return $this->find($entity, $id);
    }

    public function appendHistory(SalesEntity $entity, ?array $previous, array $current, string $kind, ?string $reason): void
    {
        $db = $this->database->connection();
        $historyTable = $this->table('stage_history', 'crm_stage_history');
        $key = ['company_id' => $this->company(), 'entity_type' => $entity->value, 'entity_id' => $current['id']];
        $closed = $db->selectOne(<<<SQL
            WITH close_clock AS (SELECT pg_catalog.clock_timestamp() AS ts)
            UPDATE {$historyTable} h
            SET exited_at = GREATEST(close_clock.ts, h.entered_at),
                dwell_time_seconds = floor(extract(epoch FROM GREATEST(close_clock.ts, h.entered_at) - h.entered_at))::bigint
            FROM close_clock
            WHERE h.company_id = ? AND h.entity_type = ? AND h.entity_id = ? AND h.exited_at IS NULL
            RETURNING h.visit_seq, h.exited_at
            SQL, array_values($key), false);
        $history = $db->table($historyTable);
        $sequence = $closed->visit_seq ?? $history->where($key)->max('visit_seq') ?? 0;
        $history->insert($key + [
            'from_pipeline_id' => $previous['pipeline_id'] ?? null,
            'from_stage_id' => $previous['stage_id'] ?? null,
            'to_pipeline_id' => $current['pipeline_id'],
            'to_stage_id' => $current['stage_id'],
            'transition_kind' => $kind,
            'visit_seq' => (int) $sequence + 1,
            'is_terminal_entry' => in_array($current['status'], ['converted', 'rejected', 'spam', 'junk', 'won', 'lost'], true),
            'entered_at' => $closed->exited_at ?? $db->raw('pg_catalog.clock_timestamp()'),
            'amount_minor_snap' => $current['amount_minor'] ?? $current['estimated_amount_minor'] ?? null,
            'currency_snap' => $current['currency'],
            'win_prob_snap' => $current['win_probability'] ?? null,
            'changed_by' => $this->database->scope()->actorId,
            'reason_text' => $reason,
        ]);
    }

    private function record(SalesEntity $entity, string $id): Builder
    {
        return $this->salesQuery($entity)->where('company_id', $this->company())->where('id', $id);
    }

    private function salesQuery(SalesEntity $entity): Builder
    {
        $db = $this->database->connection();
        $table = $this->entityTable($entity);
        $stages = $this->table('stages', 'crm_stages');

        return $db->table($table)->useWritePdo()->select($table.'.*')
            ->selectSub($db->table($stages)->select('code')->whereColumn('id', $table.'.stage_id'), 'stage_code');
    }

    private function stagesFor(SalesEntity $entity): Builder
    {
        $stages = $this->table('stages', 'crm_stages');
        $pipelines = $this->table('pipelines', 'crm_pipelines');

        return $this->database->connection()->table($stages.' as s')->useWritePdo()
            ->join($pipelines.' as p', 'p.id', '=', 's.pipeline_id')
            ->select(['s.*', 'p.transition_mode', 'p.allow_reopen', 'p.default_currency'])
            ->selectRaw('to_json(s.allowed_next_stage_ids) AS next_stages')
            ->where(fn (Builder $q) => $q->where('p.company_id', $this->company())->orWhereNull('p.company_id'))
            ->whereIn('p.entity_type', [$entity->value, 'both'])->whereNull('p.archived_at')->whereNull('s.archived_at');
    }

    private function entityTable(SalesEntity $entity): string
    {
        return $this->table($entity->value.'s', 'crm_'.$entity->value.'s');
    }

    private function table(string $salesName, string $legacyName): string
    {
        $hasV2 = (bool) $this->database->connection()->scalar("SELECT pg_catalog.to_regclass('sales.stages') IS NOT NULL", [], false);

        return $hasV2 ? 'sales.'.$salesName : 'crm.'.$legacyName;
    }

    private function company(): string
    {
        return $this->database->scope()->scopeId ?? throw new LogicException('CRM sales requires a company scope.');
    }

    /** @return array<string, mixed> */
    private function decode(?object $row): array
    {
        if ($row === null) {
            throw SalesProblems::fromCode('resource_not_found', 404, 'The CRM record is unavailable.');
        }
        $result = (array) $row;
        foreach (['custom_fields', 'gate_config', 'utm_jsonb', 'dedupe_hints_jsonb', 'enrichment_payload'] as $field) {
            if (isset($result[$field])) {
                $result[$field] = json_decode($result[$field], true, flags: JSON_THROW_ON_ERROR);
            }
        }
        if (isset($result['next_stages'])) {
            $result['allowed_next_stage_ids'] = json_decode($result['next_stages'], true, flags: JSON_THROW_ON_ERROR);
            unset($result['next_stages']);
        }

        return $result;
    }

    /** @param array<string, mixed> $fields @return array<string, mixed> */
    private function encode(array $fields): array
    {
        foreach (['custom_fields', 'utm_jsonb', 'dedupe_hints_jsonb', 'enrichment_payload'] as $key) {
            if (array_key_exists($key, $fields)) {
                $fields[$key] = json_encode((object) $fields[$key], JSON_THROW_ON_ERROR);
            }
        }

        return $fields;
    }
}
