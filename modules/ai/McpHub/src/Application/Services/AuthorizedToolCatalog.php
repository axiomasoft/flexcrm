<?php

declare(strict_types=1);

namespace FlexCrm\Modules\McpHub\Application\Services;

use FlexCrm\Modules\McpHub\Contracts\McpPrincipal;
use FlexCrm\Modules\McpHub\Contracts\OperationInvoker;
use FlexCrm\Modules\McpHub\Contracts\ToolDescriptor;
use FlexCrm\Modules\McpHub\Contracts\ToolRiskClass;

final readonly class AuthorizedToolCatalog
{
    public function __construct(private CanonicalToolRegistry $registry, private OperationInvoker $invoker) {}

    /** @param list<string> $modules @return array<string, ToolDescriptor> */
    public function forPrincipal(McpPrincipal $principal, bool $readOnly = false, array $modules = []): array
    {
        if (!in_array('ai.mcp.enabled', $principal->features, true)) {
            return [];
        }
        $visible = [];
        foreach ($this->registry->tools() as $wireName => $tool) {
            $meta = $this->isMeta($wireName);
            if (($readOnly && $tool->risk !== ToolRiskClass::Read)
                || ($modules !== [] && !$this->matchesModule($tool->name, $modules))
                || ($tool->feature !== null && !in_array($tool->feature, $principal->features, true))
                || $tool->capabilities === []
                || !in_array($tool->name, $principal->allowedTools, true)
                || array_diff($tool->capabilities, $principal->agentCapabilities) !== []
                || array_diff($tool->capabilities, $principal->activeRoleCapabilities) !== []) {
                continue;
            }
            if ($meta || $this->invoker->supports($tool)) {
                $visible[$wireName] = $tool;
            }
        }

        return $visible;
    }

    private function isMeta(string $wireName): bool
    {
        return in_array($wireName, [
            ProgressiveToolContributor::DISCOVER, ProgressiveToolContributor::DESCRIBE, ProgressiveToolContributor::INVOKE,
        ], true);
    }

    /** @param list<string> $modules */
    private function matchesModule(string $toolName, array $modules): bool
    {
        foreach ($modules as $module) {
            if (str_starts_with($toolName, $module.'_') || str_starts_with($toolName, $module.'.')) {
                return true;
            }
        }

        return false;
    }
}
