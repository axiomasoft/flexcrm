<?php

declare(strict_types=1);

namespace FlexCrm\Modules\EntityDirectory\Application\Actions;

final readonly class RegisterRuntimeEntityTypeOutput
{
    public function __construct(
        public string $typeKey,
        public string $sourceKind,
        public string $capabilityPrefix,
        public int $schemaVersion,
        public int $ddlStatementsExecuted = 0,
        public bool $replayed = false,
    ) {}

    /**
     * @return array{type_key: string, source_kind: string, capability_prefix: string, schema_version: int, ddl_statements_executed: int}
     */
    #[\NoDiscard]
    public function toArray(): array
    {
        return [
            'type_key' => $this->typeKey,
            'source_kind' => $this->sourceKind,
            'capability_prefix' => $this->capabilityPrefix,
            'schema_version' => $this->schemaVersion,
            'ddl_statements_executed' => $this->ddlStatementsExecuted,
        ];
    }

    /**
     * @param array<string, mixed> $payload
     */
    #[\NoDiscard]
    public static function fromReplay(array $payload): self
    {
        return new self(
            typeKey: is_string($payload['type_key'] ?? null) ? $payload['type_key'] : '',
            sourceKind: is_string($payload['source_kind'] ?? null) ? $payload['source_kind'] : 'runtime_sp',
            capabilityPrefix: is_string($payload['capability_prefix'] ?? null) ? $payload['capability_prefix'] : '',
            schemaVersion: is_int($payload['schema_version'] ?? null) ? $payload['schema_version'] : 1,
            ddlStatementsExecuted: 0,
            replayed: true,
        );
    }
}
