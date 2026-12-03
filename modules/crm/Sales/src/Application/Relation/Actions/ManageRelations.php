<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Application\Relation\Actions;

use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\Access\Contracts\AccessPipeline;
use FlexCrm\Modules\Access\Contracts\FieldPolicyEnforcer;
use FlexCrm\Modules\Sales\Application\Relation\Ports\RelationRepository;
use FlexCrm\Modules\Sales\Application\Request\Ports\ConversionRepository;
use FlexCrm\Modules\Sales\Application\Stage\Services\SalesCommandReplay;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Sales\Domain\Problems\SalesProblems;
use FlexCrm\Modules\Sales\Domain\Relation\RelationEndpoint;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;

final readonly class ManageRelations
{
    private const array FIELDS = ['id', 'relation_type', 'source_type', 'source_id', 'target_type', 'target_id'];

    public function __construct(
        private ScopedDatabasePort $database,
        private AccessPipeline $access,
        private FieldPolicyEnforcer $fields,
        private RelationRepository $relations,
        private ConversionRepository $locks,
        private SalesCommandReplay $replay,
    ) {}

    public function page(?string $after): array
    {
        $ids = $this->database->run(fn (): array => $this->table($this->database->connection())->whereNull('archived_at')
            ->when($after !== null, static fn (Builder $query) => $query->where('id', '>', $after))
            ->orderBy('id')->limit(100)->pluck('id')->all());
        $items = [];
        foreach ($ids as $id) {
            try {
                $items[] = $this->read($id);
            } catch (DomainProblem|WireError $error) {
                if (!in_array(($error instanceof DomainProblem ? $error->httpStatus() : $error->status), [403, 404], true)) {
                    throw $error;
                }
            }
        }

        return $items;
    }

    public function read(string $id): array
    {
        $row = $this->snapshot($id, false);
        $proofs = $this->proofs($row, null);
        [, $grant] = $proofs[0];

        return $this->access->execute($grant, function (Connection $db) use ($id, $row, $proofs): array {
            $this->recheck($proofs, false);
            if ($this->row($db, $id) !== $row) {
                throw self::changed();
            }

            return $this->project($row, $proofs);
        });
    }

    public function write(string $id, array $changes, array $command, bool $archive): array
    {
        $row = $this->snapshot($id, true);
        $updated = $changes + $row;
        $input = isset($changes['metadata']) ? ['relations' => ['metadata' => $changes['metadata']]] : [];
        $proofs = $this->proofs($row, $input);
        $newProofs = $archive ? [] : $this->proofs($updated, $input);
        [, $grant] = $proofs[0];

        return $this->access->execute($grant, function (Connection $db) use ($id, $row, $updated, $proofs, $newProofs, $grant, $command, $archive): array {
            $checked = [...$proofs, ...$newProofs];
            $this->recheck($checked, false);
            $result = $this->replay->execute($grant->companyId, 'relation:edit:'.$grant->actorId.':'.$grant->activeRoleId, $command,
                function () use ($db, $id, $row, $updated, $checked, $grant, $archive): array {
                    $codes = array_unique([$row['relation_type'], $updated['relation_type']]);
                    sort($codes);
                    foreach ($codes as $code) {
                        $this->locks->acquireLock('crm_relation_6052', $grant->companyId.':'.$code);
                    }
                    $this->recheck($checked, true);
                    if ($row !== $this->row($db, $id, true) || $row['archived_at'] !== null) {
                        throw self::changed();
                    }
                    if ($archive) {
                        $this->table($db)->where('id', $id)->update(['archived_at' => $db->raw('pg_catalog.clock_timestamp()')]);

                        return [];
                    }
                    [$source, $target] = self::endpoints($updated);
                    if ($source == $target) {
                        throw SalesProblems::invalidInput();
                    }
                    $written = $this->relations->attach($updated['relation_type'], $source, $target, $updated['metadata'], $id);

                    return $this->row($db, $written);
                });

            return $archive ? [] : $this->project($result, $newProofs);
        });
    }

    private function proofs(array $row, ?array $input): array
    {
        $fields = [...self::FIELDS, ...CreateRelationAction::metadataFields(['relations' => ['metadata' => $row['metadata']]])];
        $endpoints = self::endpoints($row);
        $facts = $this->database->run(fn (): array => array_map($this->relations->endpoint(...), $endpoints));
        [$source, $target] = $endpoints;

        return [
            [$source, $this->access->prepare('crm.'.$source->type.'.edit', $fields, input: $input, resource: $facts[0]), $facts[0]],
            [$target, $this->access->prepare('crm.'.$target->type.'.view', $fields, resource: $facts[1]), $facts[1]],
        ];
    }

    private function recheck(array $proofs, bool $lock): void
    {
        usort($proofs, static fn ($a, $b) => [$a[0]->type, $a[0]->id] <=> [$b[0]->type, $b[0]->id]);
        foreach ($proofs as [$endpoint, $grant, $facts]) {
            $this->access->execute($grant, function () use ($endpoint, $facts, $lock): void {
                if ($this->relations->endpoint($endpoint, $lock) !== $facts) {
                    throw self::changed();
                }
            });
        }
    }

    private function project(array $row, array $proofs): array
    {
        $record = array_intersect_key($row, array_flip(self::FIELDS)) + ['relations' => ['metadata' => $row['metadata']]];
        foreach ($proofs as [, $grant]) {
            $record = $this->fields->projectRead($grant->fields, $record);
        }
        if (isset($record['relations']['metadata'])) {
            $record['metadata'] = (object) $record['relations']['metadata'];
        }
        unset($record['relations']);

        return $record;
    }

    private static function endpoints(array $row): array
    {
        return [
            new RelationEndpoint($row['source_type'], $row['source_id']),
            new RelationEndpoint($row['target_type'], $row['target_id']),
        ];
    }

    private function snapshot(string $id, bool $includeArchived): array
    {
        return $this->database->run(function () use ($id, $includeArchived): array {
            $row = $this->row($this->database->connection(), $id);
            if (!$includeArchived && $row['archived_at'] !== null) {
                throw self::missing();
            }

            return $row;
        });
    }

    private function row(Connection $db, string $id, bool $lock = false): array
    {
        $query = $this->table($db)->where('id', $id);
        $row = $query->when($lock, static fn (Builder $query) => $query->lock('FOR UPDATE NOWAIT'))->first() ?? throw self::missing();

        return ['metadata' => json_decode($row->metadata, true, flags: JSON_THROW_ON_ERROR)] + (array) $row;
    }

    private function table(Connection $db): Builder
    {
        return $db->table('crm.crm_relations')->useWritePdo()->where('company_id', $this->database->scope()->scopeId);
    }

    private static function missing(): DomainProblem
    {
        return SalesProblems::fromCode('resource_not_found', 404, 'The relation is unavailable.');
    }

    private static function changed(): DomainProblem
    {
        return SalesProblems::fromCode('authorization_changed', 409, 'The relation changed during authorization.', true);
    }
}
