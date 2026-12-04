<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Settings\Application\Queries;

use FlexCrm\Modules\Settings\Domain\Contracts\SettingDefinitionCatalog;
use FlexCrm\Modules\Settings\Domain\Services\SettingsCascadeResolver;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\ExposeWire;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Sdk\Settings\SettingDefinition;

#[Operation(
    id: 'settings.definitions.list',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    transactional: false,
    summary: 'List registered setting definitions with clamped pagination and redacted secret defaults.',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/settings/definitions')]
#[ExposeWire(path: '/internal/v1/settings/definitions/list', allowedCallers: ['crm', 'ai'], mutation: false)]
#[ExposeMcp(
    name: 'settings_list_definitions',
    description: 'List setting definitions without secret values (paginated 1..50).',
    readOnlyHint: true,
)]
#[RequiresPermission('settings.schema.view')]
#[RequiresEntitlement(featureKey: 'ai.mcp.enabled', appSlot: 'plan:base')]
final readonly class ListSettingDefinitionsQuery
{
    public function __construct(
        private SettingDefinitionCatalog $definitions,
    ) {}

    #[\NoDiscard]
    public function execute(ListSettingDefinitionsInput $input, OperationContext $ctx): ListSettingDefinitionsOutput
    {
        $limit = max(1, min(50, $input->limit));
        $all = $this->definitions->all($input->modulePrefix);
        usort($all, static fn (SettingDefinition $a, SettingDefinition $b): int => strcmp($a->key, $b->key));

        if ($input->cursor !== null && $input->cursor !== '') {
            $cursor = $input->cursor;
            $all = array_values(array_filter(
                $all,
                static fn (SettingDefinition $def): bool => strcmp($def->key, $cursor) > 0,
            ));
        }

        $hasMore = count($all) > $limit;
        $slice = array_slice($all, 0, $limit);

        $items = array_map(
            static fn (SettingDefinition $def): array => [
                'setting_key' => $def->key,
                'min_editable_level' => strtolower($def->minEditableLevel->name),
                'max_override_level' => strtolower($def->maxOverrideLevel->name),
                'is_secret' => $def->secret,
                'client_visible' => $def->clientVisible,
                'default_value_json' => json_encode(
                    $def->secret ? SettingsCascadeResolver::REDACTED_SECRET : $def->defaultValue,
                    JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
                ),
                'json_schema' => json_encode(
                    $def->jsonSchema202012,
                    JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
                ),
            ],
            $slice,
        );

        $nextCursor = $hasMore && $slice !== [] ? $slice[count($slice) - 1]->key : null;

        return new ListSettingDefinitionsOutput(
            items: $items,
            nextCursor: $nextCursor,
        );
    }
}
