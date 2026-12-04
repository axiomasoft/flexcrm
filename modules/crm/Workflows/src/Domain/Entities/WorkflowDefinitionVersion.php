<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Domain\Entities;

/**
 * Immutable published or draft DAG version (`workflows.definition_versions`).
 */
final readonly class WorkflowDefinitionVersion
{
    /**
     * @param array{nodes: list<array<string, mixed>>, edges: list<array<string, mixed>>} $graphJson
     */
    public function __construct(
        public string $id,
        public string $companyId,
        public string $definitionId,
        public int $versionNo,
        public string $status,
        public string $runtimeBackend,
        public array $graphJson,
        public string $graphHash,
        public int $maxReworkRounds = 10,
        public ?string $publishedBy = null,
        public ?string $publishedAtIso = null,
    ) {}
}
