<?php

declare(strict_types=1);

namespace FlexCrm\Modules\TenantCommerce\Infrastructure;

use Commerz\Panels\Contracts\PanelPermissions;
use FlexCrm\Modules\AccessControl\Contracts\AccessPipelinePort;
use FlexCrm\Modules\OrgStructure\Contracts\AccessProofContract;
use FlexCrm\Modules\TenantCommerce\Domain\StoreScopeGuard;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Packman\Panels\Data\Panel\PanelContext;
use Packman\Panels\Data\Panel\PanelReference;
use RuntimeException;

final readonly class AzGuardPanelPermissionsAdapter implements PanelPermissions
{
    public function __construct(
        private Container $container,
        private AccessPipelinePort $access,
        private StoreScopeGuard $scope,
    ) {}

    public function allows(PanelContext $context, PanelReference $panel, string $action): bool
    {
        $request = $this->container->bound('request') ? $this->container->make('request') : null;
        $proof = $request instanceof Request ? $request->attributes->get(AccessProofContract::REQUEST_ATTRIBUTE) : null;
        if (!$proof instanceof AccessProofContract || $context->actorKind !== 'user'
            || $context->actorId !== $proof->actorId() || $context->tenant->id() !== $proof->accountId()
            || $panel->parent?->handle !== 'channel' || !Str::isUuid($panel->panelId) || !Str::isUuid($panel->parent->id)) {
            return false;
        }
        [$permission, $feature] = match ($panel->providerKey) {
            'commerz.catalog.products' => ['commerce.catalog.manage', 'commerce.catalog.enabled'],
            'commerz.pricing.price_lists' => ['commerce.price.manage', 'commerce.catalog.enabled'],
            'commerz.b2b.commerce' => [$action === 'view' ? 'commerce.quote.view' : null, 'commerce.b2b_quotes.enabled'],
            'commerz.sales.orders' => [$action === 'view' ? 'commerce.order.view' : null, 'commerce.enabled'],
            default => [null, null],
        };
        if ($permission === null || !in_array($action, ['view', 'create', 'update', 'archive'], true)) {
            return false;
        }
        try {
            $write = $action !== 'view';
            $base = $this->access->prepare($permission, [], 'commerce.enabled', input: $write ? [] : null);
            $grant = $feature === 'commerce.enabled' ? $base : $this->access->prepare($permission, [], $feature, input: $write ? [] : null);
            if ($base->policyEpoch !== $grant->policyEpoch || $grant->companyId !== $proof->companyId()
                || !in_array($grant->dataScope, ['company', 'holding_subtree', 'holding_all'], true)) {
                return false;
            }

            return $this->access->execute($grant, function () use ($grant, $panel): bool {
                $this->scope->requireStore($grant->companyId, strtolower($panel->panelId), strtolower($panel->parent->id));

                return true;
            });
        } catch (RuntimeException) {
            return false;
        }
    }
}
