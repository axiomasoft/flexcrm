<?php

declare(strict_types=1);

namespace FlexCrm\Modules\McpHub\Infrastructure\Wire;

use FlexChassis\Wire\Client\WireTransportException;
use FlexChassis\Wire\WireError;
use FlexChassis\Wire\WireOperation;
use FlexChassis\Wire\WireOutcome;
use FlexCrm\Modules\McpHub\Contracts\CanonicalJson;
use FlexCrm\Modules\McpHub\Contracts\McpCallContext;
use FlexCrm\Modules\McpHub\Contracts\OperationInvoker;
use FlexCrm\Modules\McpHub\Contracts\ToolDescriptor;
use FlexCrm\Modules\McpHub\Contracts\ToolResult;
use FlexCrm\Modules\McpHub\Contracts\ToolRiskClass;
use Illuminate\Support\Str;
use stdClass;

final readonly class WireOperationInvoker implements OperationInvoker
{
    /** @param array<string, array{cell: string, operation: WireOperation, schema: string}> $operations */
    public function __construct(private McpWireClient $wire, private array $operations, private CanonicalJson $jcs) {}

    public function supports(ToolDescriptor $tool): bool
    {
        $binding = $this->operations[$tool->name] ?? null;
        if ($binding === null || $binding['schema'] !== $tool->schemaJson()) {
            return false;
        }

        if (!$binding['operation']->mutation) {
            return $tool->risk === ToolRiskClass::Read && !$tool->requiresConfirmation && !$tool->requiresIdempotency;
        }

        if ($tool->requiresConfirmation) {
            return in_array($tool->risk, [ToolRiskClass::MutateReversible, ToolRiskClass::MutateIrreversible], true)
                && $tool->requiresIdempotency
                && $tool->confirmationTtlSeconds !== null;
        }

        return $tool->risk === ToolRiskClass::MutateReversible && !$tool->requiresIdempotency;
    }

    public function invoke(McpCallContext $context, ToolDescriptor $tool, stdClass $arguments): ToolResult
    {
        if (!$this->supports($tool)) {
            return ToolResult::error('tool_unavailable');
        }
        ['cell' => $cell, 'operation' => $operation] = $this->operations[$tool->name];
        $idempotencyKey = null;
        if ($operation->mutation) {
            if ($tool->requiresConfirmation) {
                $canonical = $this->jcs->canonicalize(json_encode($arguments, JSON_THROW_ON_ERROR), zeroFloat: true);
                $fingerprint = 'sha-256:'.hash('sha256', $canonical);
                $proof = $context->principal->confirmation;
                if ($proof === null) {
                    return new ToolResult((object) [
                        'code' => 'confirmation_required',
                        'arguments_fingerprint' => $fingerprint,
                        'confirmation_ttl_seconds' => $tool->confirmationTtlSeconds,
                    ], inputRequired: true);
                }
                if ($proof->toolName !== $tool->name || !hash_equals($tool->contractHash, $proof->contractHash)
                    || !hash_equals($fingerprint, $proof->argumentsFingerprint) || $proof->expiresAt <= time()
                    || $proof->expiresAt - $proof->issuedAt > $tool->confirmationTtlSeconds) {
                    return ToolResult::error('invalid_confirmation');
                }
                $idempotencyKey = $proof->idempotencyKey;
            } else {
                $idempotencyKey = 'auto:'.(string) Str::uuid7();
            }
        }
        try {
            $result = $this->wire->call($context, $cell, $operation, $arguments, $idempotencyKey);
        } catch (WireError|WireTransportException) {
            return ToolResult::error('operation_unavailable');
        }

        return match (true) {
            $result->outcome === WireOutcome::Applied && $result->data !== null => new ToolResult($result->data),
            $result->status === 403 || $result->status === 404 => ToolResult::error('tool_unavailable'),
            default => ToolResult::error('operation_rejected'),
        };
    }
}
