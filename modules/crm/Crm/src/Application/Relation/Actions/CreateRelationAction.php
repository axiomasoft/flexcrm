<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Crm\Application\Relation\Actions;

use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexCrm\Modules\AccessControl\Contracts\AccessPipelinePort;
use FlexCrm\Modules\AccessControl\Contracts\ResolvedFieldPolicy;
use FlexCrm\Modules\Crm\Application\Relation\Ports\RelationRepository;
use FlexCrm\Modules\Crm\Application\Request\Ports\ConversionRepository;
use FlexCrm\Modules\Crm\Contracts\CrmProblem;
use FlexCrm\Modules\Crm\Contracts\IdempotencyRepository;
use FlexCrm\Modules\Crm\Domain\Relation\RelationEndpoint;

final readonly class CreateRelationAction
{
    public function __construct(
        private AccessPipelinePort $access,
        private ScopedDatabasePort $database,
        private RelationRepository $relations,
        private ConversionRepository $locks,
        private IdempotencyRepository $idempotency,
    ) {}

    /** @param array<string, mixed> $metadata */
    public function execute(string $code, RelationEndpoint $source, RelationEndpoint $target, array $metadata, string $key, string $hash): string
    {
        if (preg_match('/\A[a-z][a-z0-9_.-]{0,63}\z/', $code) !== 1 || $source == $target) {
            throw CrmProblem::invalidInput();
        }
        [$sourceFacts, $targetFacts] = $this->database->run(fn (): array => [
            $this->relations->endpoint($source), $this->relations->endpoint($target),
        ]);
        $input = ['relations' => ['metadata' => $metadata]];
        $edit = $this->access->prepare('crm.'.$source->type.'.edit', self::metadataFields($input),
            input: $input, resource: $sourceFacts);
        $view = $this->access->prepare('crm.'.$target->type.'.view', [], resource: $targetFacts);

        return $this->access->execute($edit, fn (): string => $this->access->execute($view,
            function () use ($edit, $source, $target, $sourceFacts, $targetFacts, $code, $metadata, $key, $hash): string {
                $scope = 'crm.relation.create';
                $this->locks->acquireLock('crm_idempotency', $edit->companyId.':'.$scope.':'.$key);
                $replay = $this->idempotency->begin($edit->companyId, $scope, $key, $hash);
                if ($replay !== null) {
                    return $replay['payload']['id'];
                }
                $this->locks->acquireLock('crm_relation_6052', $edit->companyId.':'.$code);
                $endpoints = [[$source, $sourceFacts], [$target, $targetFacts]];
                usort($endpoints, static fn (array $a, array $b): int => [$a[0]->type, $a[0]->id] <=> [$b[0]->type, $b[0]->id]);
                foreach ($endpoints as [$endpoint, $facts]) {
                    if ($this->relations->endpoint($endpoint, lock: true) !== $facts) {
                        throw new CrmProblem('authorization_changed', 409, 'A relation endpoint changed. Refresh and retry.');
                    }
                }
                $id = $this->relations->attach($code, $source, $target, $metadata);
                $this->idempotency->complete($edit->companyId, $scope, $key, 201, ['id' => $id]);

                return $id;
            }));
    }
    /** @param array<mixed> $fields @return list<string> */
    public static function metadataFields(array $fields, string $parent = ''): array
    {
        $paths = [];
        foreach ($fields as $key => $value) {
            $path = is_int($key) ? $parent : ltrim($parent.'.'.$key, '.');
            if (!ResolvedFieldPolicy::validPath($path) || (is_string($key) && str_contains($key, '.'))) {
                throw CrmProblem::invalidInput();
            }
            $paths[$path] = true;
            if (is_array($value)) {
                $paths += array_fill_keys(self::metadataFields($value, $path), true);
            }
        }

        return array_keys($paths);
    }
}
