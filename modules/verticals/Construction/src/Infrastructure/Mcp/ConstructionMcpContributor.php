<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction\Infrastructure\Mcp;

use RuntimeException;
use stdClass;

final class ConstructionMcpContributor
{
    public const SLOT = 'app:construction';
    public const ENABLED = 'vert.construction.enabled';

    private const SUBCONTRACTOR_TOOLS = ['construction.list_objects', 'construction.list_work_orders'];
    private const QUOTAS = [
        'construction.validate_estimate_421pr' => 'vert.construction.smeta_runs.monthly',
        'construction.submit_external_package' => 'vert.construction.external_submit',
    ];

    /** @return list<stdClass> */
    public function publication(): array
    {
        $path = dirname(__DIR__, 6).'/contracts/ai/wave15-vertical-mcp.json';
        $source = is_readable($path) ? file_get_contents($path) : false;
        $catalog = json_decode($source ?: throw new RuntimeException('Construction MCP publication is unavailable.'),
            flags: JSON_THROW_ON_ERROR);

        return array_values(array_filter($catalog, static fn (stdClass $tool): bool => str_starts_with($tool->name, 'construction.')));
    }

    /** @return array<string, string> MCP quota keys indexed by metered operation. */
    public function quotas(): array
    {
        return self::QUOTAS;
    }

    /**
     * @param list<string> $activeSlots Verified current tariff slots.
     * @param list<string> $features Verified current entitlements.
     * @param list<string> $permissions Intersection of the agent and active role permissions.
     * @return list<stdClass>
     */
    public function descriptors(array $activeSlots, array $features, array $permissions, string $role): array
    {
        if (!in_array(self::SLOT, $activeSlots, true) || !in_array('ai.mcp.enabled', $features, true)
            || !in_array(self::ENABLED, $features, true)) {
            return [];
        }

        $write = in_array('mcp.write.enabled', $features, true);

        return array_values(array_filter($this->publication(), static fn (stdClass $tool): bool =>
            ($role !== 'cns_subcontractor_viewer' || in_array($tool->name, self::SUBCONTRACTOR_TOOLS, true))
            && ($tool->risk_class === 'read' || $write)
            && in_array($tool->tariff_feature, $features, true)
            && in_array($tool->required_capability, $permissions, true)));
    }
}
