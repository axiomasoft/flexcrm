<?php

declare(strict_types=1);

namespace FlexCrm\Modules\McpHub\Application\Services;

use FlexCrm\Modules\McpHub\Contracts\CanonicalJson;
use FlexCrm\Modules\McpHub\Contracts\McpFailure;
use FlexCrm\Modules\McpHub\Contracts\ToolDescriptor;
use FlexCrm\Modules\McpHub\Contracts\ToolRiskClass;
use stdClass;

final class CanonicalToolRegistry
{
    /** @var array<string, ToolDescriptor> */
    private array $tools = [];

    public function __construct(private readonly ToolSchemaValidator $validator, private readonly CanonicalJson $jcs) {}

    public function register(stdClass $descriptor): void
    {
        $name = $descriptor->name ?? null;
        if (!is_string($name) || !preg_match('/\A(?!mcp__)[a-z][a-z0-9_]{2,63}\z/', $name)) {
            throw new McpFailure('invalid_canonical_tool_name');
        }
        $logicalTool = $descriptor->{'x-flexcrm-logical-tool'} ?? null;
        if ($logicalTool !== null && (!is_string($logicalTool) || !preg_match('/\A[a-z][a-z0-9_]{1,20}\.[a-z][a-z0-9_]{2,47}\z/', $logicalTool))) {
            throw new McpFailure('invalid_canonical_tool_name');
        }
        $wireName = $name;
        if ((property_exists($descriptor, 'wire_name') && $descriptor->wire_name !== $wireName) || isset($this->tools[$wireName])) {
            throw new McpFailure('invalid_wire_tool_name');
        }
        $schema = $descriptor->input_schema ?? null;
        $description = $descriptor->description ?? null;
        $risk = $this->risk($descriptor);
        $feature = $descriptor->tariff_feature ?? $descriptor->tariff_slot ?? null;
        $capabilities = $descriptor->required_permissions ?? [$descriptor->required_capability ?? null];
        $requiresConfirmation = $descriptor->requires_confirmation ?? false;
        $confirmationTtl = $descriptor->confirmation_ttl_seconds ?? null;
        $requiresIdempotency = $descriptor->idempotency_required ?? false;
        if (!$schema instanceof stdClass || !is_string($description) || $risk === null
            || ($feature !== null && (!is_string($feature) || $feature === ''))
            || !is_bool($requiresConfirmation) || !is_bool($requiresIdempotency)
            || ($confirmationTtl !== null && (!is_int($confirmationTtl) || $confirmationTtl < 1 || $confirmationTtl > 300))
            || !is_array($capabilities) || !array_is_list($capabilities)) {
            throw new McpFailure('invalid_tool_descriptor');
        }
        foreach ($capabilities as $capability) {
            if (!is_string($capability) || !preg_match('/\A[a-z][a-z0-9_]*(?:\.[a-z0-9_]+){1,4}\z/', $capability)) {
                throw new McpFailure('invalid_tool_capability');
            }
        }
        $this->validator->assertDescription($description);
        $this->validator->lint($schema);

        $contract = clone $descriptor;
        unset($contract->contract_hash);
        $canonical = $this->jcs->canonicalize(json_encode($contract, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION), zeroFloat: true);
        $digest = hash('sha256', $canonical);
        $published = $descriptor->contract_hash ?? null;
        if ($published !== null && $published !== 'sha-256:'.$digest && $published !== 'jcs-sha256-v1:'.$digest) {
            throw new McpFailure('invalid_published_contract_hash');
        }
        $this->tools[$wireName] = new ToolDescriptor(
            $name, $wireName, $description, $risk, $feature, $capabilities,
            $this->jcs->canonicalize(json_encode($schema, JSON_THROW_ON_ERROR), zeroFloat: true),
            'sha-256:'.$digest,
            $requiresConfirmation, $confirmationTtl, $requiresIdempotency,
        );
    }

    /** @return array<string, ToolDescriptor> */
    public function tools(): array
    {
        $tools = $this->tools;
        ksort($tools, SORT_STRING);

        return $tools;
    }

    private function risk(stdClass $descriptor): ?ToolRiskClass
    {
        if (is_string($descriptor->risk_class ?? null)) {
            return ToolRiskClass::tryFrom($descriptor->risk_class);
        }
        return match ($descriptor->read_only ?? null) {
            true => ToolRiskClass::Read,
            false => ($descriptor->destructive ?? false) === true ? ToolRiskClass::MutateIrreversible : ToolRiskClass::MutateReversible,
            default => null,
        };
    }
}
