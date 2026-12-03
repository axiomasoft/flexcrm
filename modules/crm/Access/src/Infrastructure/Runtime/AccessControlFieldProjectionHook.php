<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Infrastructure\Runtime;

use Closure;
use FlexChassis\Runtime\Operations\CompiledOperationSpec;
use FlexChassis\Runtime\Operations\FieldProjectionHook;
use FlexCrm\Modules\Access\Application\Services\FieldPolicyEnforcer;
use FlexCrm\Modules\Access\Contracts\ResolvedFieldPolicy;

/**
 * Host-injected Access adapter implementing the product-neutral Ring 0 `FieldProjectionHook` (`ADR-N01`, `ADR-N19`, `S17`).
 *
 * Bridges `OperationPipeline` Tx0 write admission and Tx0-post recursive output projection
 * to `FieldPolicyEnforcer` without introducing any product literals into `packages/runtime`.
 *
 * @phpstan-import-type FlsFieldRule from FieldPolicyEnforcer
 * @phpstan-type ResolvedOperationFls array{
 *     entity_type: string,
 *     policy: array<string, FlsFieldRule>|ResolvedFieldPolicy,
 *     is_stage_transition?: bool,
 *     required_on_stage_keys?: list<string>,
 *     is_rag_context?: bool,
 *     transport_keys?: list<string>
 * }
 */
final readonly class AccessControlFieldProjectionHook implements FieldProjectionHook
{
    /**
     * @param Closure(CompiledOperationSpec, object): ?ResolvedOperationFls $policyResolver
     */
    public function __construct(
        private FieldPolicyEnforcer $enforcer,
        private Closure $policyResolver,
    ) {}

    public function assertInputWritable(CompiledOperationSpec $op, array|object $input, object $ctx): void
    {
        if (!$op->mutation) {
            return;
        }

        $resolved = ($this->policyResolver)($op, $ctx);
        if ($resolved === null) {
            return;
        }

        $ignoredTransportKeys = $this->extractTransportKeys($op, $resolved['transport_keys'] ?? []);
        $providedFieldKeys = FieldPolicyEnforcer::extractProvidedFieldKeys($input, $ignoredTransportKeys);

        $this->enforcer->assertWritableOrFail(
            entityType: $resolved['entity_type'],
            providedFieldKeys: $providedFieldKeys,
            policy: $resolved['policy'],
            isStageTransition: $resolved['is_stage_transition'] ?? false,
            requiredOnStageKeys: $resolved['required_on_stage_keys'] ?? [],
        );
    }

    public function projectOutput(
        CompiledOperationSpec $op,
        array $payload,
        object $ctx,
        bool $isExportContext = false,
    ): array {
        $resolved = ($this->policyResolver)($op, $ctx);
        if ($resolved === null) {
            return $payload;
        }

        return $this->enforcer->sanitizeRecord(
            entityType: $resolved['entity_type'],
            record: $payload,
            policy: $resolved['policy'],
            isExportContext: $isExportContext,
            isRagContext: $resolved['is_rag_context'] ?? false,
        );
    }

    /**
     * @param list<string> $explicitTransportKeys
     * @return list<string>
     */
    private function extractTransportKeys(CompiledOperationSpec $op, array $explicitTransportKeys): array
    {
        $keys = $explicitTransportKeys;

        if (is_array($op->rest) && is_array($op->rest['routeBindings'] ?? null)) {
            foreach ($op->rest['routeBindings'] as $targetProperty) {
                if (is_string($targetProperty) && $targetProperty !== '') {
                    $keys[] = $targetProperty;
                }
            }
        }

        return array_values(array_unique($keys));
    }
}
