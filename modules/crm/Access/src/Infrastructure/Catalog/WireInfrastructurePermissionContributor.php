<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Infrastructure\Catalog;

use FlexCrm\Modules\Access\Domain\ValueObjects\CompiledPermissionEntry;
use FlexCrm\Sdk\Access\PermissionCatalogContributor;
use FlexCrm\Sdk\Access\PermissionDefinition;

/**
 * Infrastructure Wire & Webhook permissions (`grantableToCustomRoles = false`).
 * Restricted to `WireServicePrincipal` and system transport routes (`S05` §1.3.К).
 */
final readonly class WireInfrastructurePermissionContributor implements PermissionCatalogContributor
{
    /** @var list<array{key: string, domain: string, title: string}> */
    private const array INFRA_PERMISSIONS = [
        ['key' => 'wire.central.entitlements_sync', 'domain' => 'wire', 'title' => 'Sync entitlements via Wire'],
        ['key' => 'wire.central.seats_allocate', 'domain' => 'wire', 'title' => 'Allocate seats via Wire'],
        ['key' => 'wire.central.ai_metering', 'domain' => 'wire', 'title' => 'Meter AI credits via Wire'],
        ['key' => 'wire.central.identity_assert', 'domain' => 'wire', 'title' => 'Assert identity via Wire'],
        ['key' => 'wire.crm.access_evaluate', 'domain' => 'wire', 'title' => 'Evaluate access batch via Wire'],
        ['key' => 'wire.crm.entities_authority', 'domain' => 'wire', 'title' => 'Resolve entity authority via Wire'],
        ['key' => 'wire.crm.sales_ingest', 'domain' => 'wire', 'title' => 'Ingest sales events via Wire'],
        ['key' => 'wire.crm.settings_snapshot', 'domain' => 'wire', 'title' => 'Fetch settings snapshot via Wire'],
        ['key' => 'wire.files.acl_sync', 'domain' => 'wire', 'title' => 'Sync file ACL mirrors via Wire'],
        ['key' => 'wire.files.render_snapshot', 'domain' => 'wire', 'title' => 'Render document snapshot via Wire'],
        ['key' => 'wire.files.collab_bump_pv', 'domain' => 'wire', 'title' => 'Bump collab permission version via Wire'],
        ['key' => 'wire.messenger.discussion_sync', 'domain' => 'wire', 'title' => 'Sync entity discussions via Wire'],
        ['key' => 'wire.messenger.notify_dispatch', 'domain' => 'wire', 'title' => 'Dispatch notifications via Wire'],
        ['key' => 'wire.feed.audit_append', 'domain' => 'wire', 'title' => 'Append WORM audit log via Wire'],
        ['key' => 'wire.feed.activity_publish', 'domain' => 'wire', 'title' => 'Publish activity stream via Wire'],
        ['key' => 'wire.ai.mcp_dispatch', 'domain' => 'wire', 'title' => 'Dispatch MCP operation via Wire'],
        ['key' => 'wire.ai.rag_retrieve', 'domain' => 'wire', 'title' => 'Retrieve RAG chunks via Wire'],
        ['key' => 'wire.ai.egress_proxy', 'domain' => 'wire', 'title' => 'Invoke governed egress proxy via Wire'],
        ['key' => 'webhooks.messenger.inbound', 'domain' => 'webhooks', 'title' => 'Receive inbound messenger webhooks'],
        ['key' => 'webhooks.audit.outbound', 'domain' => 'webhooks', 'title' => 'Dispatch outbound audit webhooks'],
        ['key' => 'webhooks.billing.inbound', 'domain' => 'webhooks', 'title' => 'Receive inbound billing webhooks'],
    ];

    /**
     * @return list<PermissionDefinition>
     */
    public function permissions(): array
    {
        $definitions = [];
        foreach (self::INFRA_PERMISSIONS as $item) {
            $definitions[] = new PermissionDefinition(
                key: $item['key'],
                domain: $item['domain'],
                title: $item['title'],
                description: 'Service-principal-only infrastructure capability (non-grantable to custom roles).',
                supportedScopes: ['account'],
                sensitive: true,
            );
        }

        return $definitions;
    }

    public function rolePresetGrants(): array
    {
        return [];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function permissionMetadata(): array
    {
        $meta = [];
        foreach (self::INFRA_PERMISSIONS as $item) {
            $meta[$item['key']] = [
                'risk_class' => CompiledPermissionEntry::RISK_ELEVATED,
                'tariff_slot' => 'plan:base',
                'requires_app_seat' => false,
                'grantable_to_custom_roles' => false,
                'is_system_capability' => false,
            ];
        }

        return $meta;
    }
}
