<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Application\Queries;

use FlexCrm\Modules\VerticalHost\Domain\Contracts\InstalledAppRepository;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\ExposeWire;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

#[Operation(
    id: 'vertical_host.apps.list_installed',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    transactional: true,
    defaultTimeoutMs: 3000,
    summary: 'List installed vertical and external applications in the active account.',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/vertical-host/apps', successStatus: 200)]
#[ExposeWire(path: '/internal/v1/vertical-host/apps/list', allowedCallers: ['crm', 'central', 'ai'], mutation: false)]
#[ExposeMcp(
    name: 'vertical_host_list_installed_apps',
    description: 'List installed vertical and external applications in the current account.',
    readOnlyHint: true,
    destructiveHint: false,
    idempotentHint: true,
)]
#[RequiresPermission(permissionKey: 'vertical_host.apps.view')]
final readonly class ListInstalledAppsQuery
{
    public function __construct(
        private InstalledAppRepository $installedApps,
    ) {}

    #[\NoDiscard]
    public function execute(ListInstalledAppsInput $input, OperationContext $ctx): ListInstalledAppsOutput
    {
        $rows = $this->installedApps->listForAccount($ctx->accountId->value);
        $items = [];

        foreach ($rows as $app) {
            if ($input->deliveryTier !== null && $input->deliveryTier !== '' && $app->deliveryTier !== $input->deliveryTier) {
                continue;
            }
            $items[] = [
                'id' => $app->id,
                'app_code' => $app->appCode->value,
                'slug' => $app->slug,
                'delivery_tier' => $app->deliveryTier,
                'trust_tier' => $app->trustTier,
                'tariff_slot' => $app->tariffSlot,
                'companion_external_slot' => $app->companionExternalSlot,
                'lifecycle_state' => $app->lifecycleState->value,
                'installed_version' => $app->installedVersion,
                'seed_checksum_sha256' => $app->seedChecksumSha256,
            ];
        }

        return new ListInstalledAppsOutput(
            apps: $items,
            totalCount: count($items),
        );
    }
}
