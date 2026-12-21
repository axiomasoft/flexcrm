<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Infrastructure\Persistence\Repositories;

use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexCrm\Modules\Sales\Application\Dtos\ReadPipelineViewInput;
use Illuminate\Database\Query\Builder;
use LogicException;

final readonly class ReadPipelineViewRepository
{
    public function __construct(private ScopedDatabasePort $database) {}

    /** @return array{rows: list<array<string, mixed>>, has_more: bool} */
    public function page(ReadPipelineViewInput $input): array
    {
        $query = $this->baseQuery();

        if ($input->pipelineId !== null) {
            $query->where('d.pipeline_id', $input->pipelineId);
        }
        if ($input->stageId !== null) {
            $query->where('d.stage_id', $input->stageId);
        }
        if ($input->status !== null) {
            $query->where('d.status', $input->status);
        }
        if ($input->ownerId !== null) {
            $query->where('d.owner_id', $input->ownerId);
        }
        if ($input->search !== null) {
            $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $input->search);
            $pattern = '%'.$escaped.'%';
            $query->whereRaw("d.title ILIKE ? ESCAPE '\\'", [$pattern]);
        }

        if ($input->after !== null) {
            $query->where('d.id', $input->dir === 'desc' ? '<' : '>', $input->after);
        }

        if ($input->sort !== 'id') {
            $query->orderBy('d.'.$input->sort, $input->dir);
        }
        $query->orderBy('d.id', $input->dir);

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
        foreach ($this->baseQuery()->whereIn('d.id', $ids)->get() as $row) {
            $record = self::decode($row);
            $indexed[(string) $record['id']] = $record;
        }

        return $indexed;
    }

    /**
     * Returns ordered stages for the given pipeline (or all active deal pipelines in the company).
     *
     * @return list<array<string, mixed>>
     */
    public function stages(?string $pipelineId): array
    {
        $stagesTable = $this->table('stages', 'crm_stages');
        $pipelinesTable = $this->table('pipelines', 'crm_pipelines');

        $query = $this->database->connection()->table($stagesTable.' as s')->useWritePdo()
            ->join($pipelinesTable.' as p', 'p.id', '=', 's.pipeline_id')
            ->select([
                's.id',
                's.pipeline_id',
                's.code',
                's.name',
                's.semantics',
                's.sort_order',
                's.color_hex',
                's.win_probability',
                's.default_forecast_category',
                's.gate_config',
            ])
            ->where('s.company_id', $this->company())
            ->whereNull('s.archived_at')
            ->whereNull('p.archived_at')
            ->whereIn('p.entity_type', ['deal', 'both']);

        if ($pipelineId !== null) {
            $query->where('s.pipeline_id', $pipelineId);
        }

        return $query->orderBy('s.sort_order', 'asc')->orderBy('s.id', 'asc')->get()
            ->map(static function (object $row): array {
                $required = [];
                if (isset($row->gate_config) && is_string($row->gate_config)) {
                    $decoded = json_decode($row->gate_config, true);
                    if (is_array($decoded) && isset($decoded['required_fields']) && is_array($decoded['required_fields'])) {
                        $required = array_values(array_filter($decoded['required_fields'], 'is_string'));
                    }
                }

                return [
                    'id' => (string) $row->id,
                    'pipeline_id' => (string) $row->pipeline_id,
                    'code' => (string) $row->code,
                    'name' => (string) $row->name,
                    'semantics' => (string) $row->semantics,
                    'sort_order' => (int) $row->sort_order,
                    'color_hex' => $row->color_hex !== null ? (string) $row->color_hex : null,
                    'win_probability' => (int) $row->win_probability,
                    'default_forecast_category' => (string) $row->default_forecast_category,
                    'required_fields' => $required,
                ];
            })
            ->all();
    }

    private function baseQuery(): Builder
    {
        $deals = $this->table('deals', 'crm_deals');
        $stages = $this->table('stages', 'crm_stages');

        return $this->database->connection()->table($deals.' as d')->useWritePdo()
            ->join($stages.' as s', 's.id', '=', 'd.stage_id')
            ->select(['d.*', 's.code as stage_code', 's.name as stage_name', 's.semantics as stage_semantics'])
            ->where('d.company_id', $this->company())
            ->whereNull('d.archived_at');
    }

    private function table(string $salesName, string $legacyName): string
    {
        $hasV2 = (bool) $this->database->connection()->scalar("SELECT pg_catalog.to_regclass('sales.stages') IS NOT NULL", [], false);

        return $hasV2 ? 'sales.'.$salesName : 'crm.'.$legacyName;
    }

    private function company(): string
    {
        return $this->database->scope()->scopeId ?? throw new LogicException('CRM pipeline view requires a company scope.');
    }

    /** @return array<string, mixed> */
    private static function decode(object $row): array
    {
        $result = (array) $row;
        foreach (['custom_fields'] as $field) {
            if (isset($result[$field]) && is_string($result[$field])) {
                $result[$field] = json_decode($result[$field], true, flags: JSON_THROW_ON_ERROR);
            }
        }

        return $result;
    }
}
