<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Infrastructure\Persistence\Repositories;

use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexCrm\Modules\Sales\Application\Relation\Ports\RelationRepository;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Sales\Domain\Problems\SalesProblems;
use FlexCrm\Modules\Sales\Domain\Relation\RelationEndpoint;
use Illuminate\Database\Query\Builder;
use LogicException;

final readonly class PgRelationRepository implements RelationRepository
{
    public function __construct(private ScopedDatabasePort $database) {}

    public function endpoint(RelationEndpoint $endpoint, bool $lock = false): array
    {
        $table = match ($endpoint->type) {
            'company' => 'crm.crm_companies',
            default => 'crm.crm_'.$endpoint->type.'s',
        };
        $query = $this->database->connection()->table($table)->useWritePdo()->where('id', $endpoint->id)
            ->where('company_id', $this->company())->whereNull('archived_at');
        if ($lock) {
            $query->lockForUpdate();
        }
        $columns = ['company_id', 'owner_id', 'owner_department_id'];
        if (!in_array($endpoint->type, ['company', 'contact'], true)) {
            array_push($columns, 'pipeline_id', 'stage_id');
        }
        $row = $query->first($columns) ?? throw SalesProblems::fromCode('resource_not_found', 404, 'The relation endpoint is unavailable.');

        return [
            'company_id' => $row->company_id, 'owner_id' => $row->owner_id,
            'department_id' => $row->owner_department_id, 'pipeline_id' => $row->pipeline_id ?? null, 'stage' => $row->stage_id ?? null,
        ];
    }

    public function attach(string $code, RelationEndpoint $source, RelationEndpoint $target, array $metadata, ?string $replaceId = null): string
    {
        $db = $this->database->connection();
        $company = $this->company();
        $definition = $db->table('crm.crm_relation_defs')->useWritePdo()->where('code', $code)->whereNull('archived_at')
            ->where(static fn (Builder $q) => $q->where('company_id', $company)->orWhereNull('company_id'))
            ->orderByRaw('company_id IS NULL')->first();
        if ($definition !== null && !$definition->is_directed
            && (($definition->source_type === $definition->target_type && strcmp($source->id, $target->id) > 0)
                || ($definition->source_type !== $definition->target_type && $source->type === $definition->target_type))) {
            [$source, $target] = [$target, $source];
        }
        if ($definition === null || $definition->source_type !== $source->type || $definition->target_type !== $target->type) {
            throw SalesProblems::fromCode('invalid_relation_type', 422, 'The relation type does not permit these endpoints.');
        }
        $edges = $db->table('crm.crm_relations')->useWritePdo()->where('company_id', $company)
            ->where('relation_type', $code)->whereNull('archived_at')
            ->when($replaceId !== null, static fn (Builder $query) => $query->where('id', '<>', $replaceId));
        $sameTypeSymmetric = !$definition->is_directed && $source->type === $target->type;
        $from = fn (): int => $this->edgeCount(clone $edges, $source, 'source', $sameTypeSymmetric);
        $to = fn (): int => $this->edgeCount(clone $edges, $target, 'target', $sameTypeSymmetric);
        if (($definition->max_targets !== null && $from() >= $definition->max_targets)
            || ($definition->max_sources !== null && $to() >= $definition->max_sources)
            || ($sameTypeSymmetric && $definition->max_targets !== null && $to() >= $definition->max_targets)
            || ($sameTypeSymmetric && $definition->max_sources !== null && $from() >= $definition->max_sources)) {
            throw SalesProblems::fromCode('relation_cardinality_exceeded', 409, 'The relation cardinality limit has been reached.');
        }

        $values = [
            'relation_type' => $code, 'source_type' => $source->type, 'source_id' => $source->id,
            'target_type' => $target->type, 'target_id' => $target->id,
            'metadata' => json_encode((object) $metadata, JSON_THROW_ON_ERROR),
        ];
        if ($replaceId !== null) {
            $db->table('crm.crm_relations')->where(['company_id' => $company, 'id' => $replaceId])->update($values);

            return $replaceId;
        }

        return (string) $db->table('crm.crm_relations')->insertGetId($values + [
            'company_id' => $company, 'created_by' => $this->database->scope()->actorId,
        ]);
    }

    private function edgeCount(Builder $edges, RelationEndpoint $endpoint, string $direction, bool $either): int
    {
        return $edges->where(static function (Builder $query) use ($endpoint, $direction, $either): void {
            $query->where([$direction.'_type' => $endpoint->type, $direction.'_id' => $endpoint->id]);
            if ($either) {
                $other = $direction === 'source' ? 'target' : 'source';
                $query->orWhere([$other.'_type' => $endpoint->type, $other.'_id' => $endpoint->id]);
            }
        })->count();
    }

    private function company(): string
    {
        return $this->database->scope()->scopeId ?? throw new LogicException('CRM relations require a company scope.');
    }
}
