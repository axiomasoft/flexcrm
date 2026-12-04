<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Settings\Application\Queries;

use FlexCrm\Modules\Settings\Domain\Contracts\SettingDefinitionCatalog;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

final readonly class ListSettingsModulesInput
{
    public function __construct(
        public ?string $filterPrefix = null,
    ) {}
}

final readonly class SettingsModuleSummaryItem
{
    public function __construct(
        public string $modulePrefix,
        public int $definitionsCount,
    ) {}
}

final readonly class ListSettingsModulesOutput
{
    /**
     * @param list<SettingsModuleSummaryItem> $modules
     */
    public function __construct(
        public array $modules,
        public int $totalModules,
    ) {}
}

#[Operation(
    id: 'settings.modules.list',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    transactional: false,
    summary: 'List module namespaces that contribute declarative settings to the AOT catalog.',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/settings/modules')]
#[ExposeMcp(
    name: 'settings_list_modules',
    description: 'List module prefixes registered in the settings catalog and their definition counts.',
    readOnlyHint: true,
)]
#[RequiresPermission('settings.schema.view')]
#[RequiresEntitlement(featureKey: 'ai.mcp.enabled', appSlot: 'plan:base')]
final readonly class ListSettingsModulesQuery
{
    public function __construct(
        private SettingDefinitionCatalog $definitions,
    ) {}

    #[\NoDiscard]
    public function execute(ListSettingsModulesInput $in, OperationContext $ctx): ListSettingsModulesOutput
    {
        $counts = [];
        foreach ($this->definitions->all($in->filterPrefix) as $definition) {
            $prefix = explode('.', $definition->key, 2)[0];
            $counts[$prefix] = ($counts[$prefix] ?? 0) + 1;
        }
        ksort($counts, SORT_STRING);

        $modules = [];
        foreach ($counts as $prefix => $count) {
            $modules[] = new SettingsModuleSummaryItem(
                modulePrefix: $prefix,
                definitionsCount: $count,
            );
        }

        return new ListSettingsModulesOutput(
            modules: $modules,
            totalModules: count($modules),
        );
    }
}
