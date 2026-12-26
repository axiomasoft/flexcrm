<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Infrastructure\Federation;

use Closure;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Access\Contracts\FieldPolicyEnforcer;
use FlexCrm\Modules\Access\Contracts\ResolvedFieldPolicy;
use FlexCrm\Modules\VerticalHost\Domain\Contracts\ExternalEntityLinkRepository;
use FlexCrm\Modules\VerticalHost\Domain\Entities\ExternalEntityLink;
use FlexCrm\Sdk\Entity\EntityAccessDecision;
use FlexCrm\Sdk\Entity\EntityAccessRequestItem;
use FlexCrm\Sdk\Entity\EntityRef;
use FlexCrm\Sdk\Entity\EntitySummaryItem;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Sdk\Placements\PlacementSlot;
use FlexCrm\Sdk\Verticals\PurgeBlocker;

/**
 * Federated `EntityAuthority` adapter for `aifina.invoice`, `aifina.act_reconciliation`,
 * and `aifina.posting_journal` (`ADR-N12`, `ADR-N24`, `CF-10`, `CF-22`).
 *
 * Behavior on `entities.get_summary_batch`:
 * - Actor WITH personal `app:accounting` seat + required `aifina.*` capability receives the full
 *   FLS-projected preview card (via `FieldPolicyEnforcer::projectRead()`).
 * - Actor WITHOUT `app:accounting` seat (e.g. 98 `plan:base` employees, including account owner without seat):
 *   - For `aifina.invoice` and `aifina.act_reconciliation`: receives `RedactedEntityBadge`
 *     (`badge_kind: "accounting_restricted"`, `amount: null`, `redacted: true`, 0 financial leaks).
 *   - For `aifina.posting_journal`: receives `not_found` / hidden anti-oracle (`ADR-N12`).
 */
final readonly class AiFinaEntityAuthorityAdapter
{
    public const array SUPPORTED_TYPES = [
        'aifina.invoice',
        'aifina.act_reconciliation',
        'aifina.posting_journal',
    ];

    public const int STATUTORY_RETENTION_DAYS_402FZ = 1825;
    public const string REDACTED_BADGE_KIND = 'accounting_restricted';
    public const string REDACTED_BADGE_LABEL = 'Доступ ограничен';
    public const string REDACTED_UPDATED_AT_ISO = '1970-01-01T00:00:00Z';

    /**
     * @param ?Closure(OperationContext): list<string> $capabilitiesResolver
     * @param ?Closure(OperationContext, string): bool $redactedStatusAuthorizer
     */
    public function __construct(
        private ExternalEntityLinkRepository $links,
        private ?FieldPolicyEnforcer $fieldPolicyEnforcer = null,
        private JcsCanonicalizer $canonicalizer = new JcsCanonicalizer(),
        private ?Closure $capabilitiesResolver = null,
        private AiFinaFederatedModule $federatedModule = new AiFinaFederatedModule(),
        private ?string $poolOwnerContact = null,
        private ?Closure $redactedStatusAuthorizer = null,
        private bool $allowRedactedBadgeWithoutSeat = true,
        private bool $f1ReadOnlyProfile = true,
        private string $adapterVersion = AiFinaFederatedModule::ADAPTER_V1_VERSION,
        private string $uiSchemaVersion = AiFinaFederatedModule::UI_SCHEMA_VERSION,
        private string $transportVersion = AiFinaFederatedModule::TRANSPORT_VERSION,
    ) {}

    /**
     * @return list<string>
     */
    #[\NoDiscard]
    public function supportedTypes(): array
    {
        return self::SUPPORTED_TYPES;
    }

    /**
     * Resolves rich wire summary payloads for `entities.get_summary_batch` (`aifina.entities.get_summary_batch`).
     *
     * @param list<string|EntityRef> $refs
     * @param list<string> $activeCapabilities
     * @return array<string, array<string, mixed>> Keyed by `<type>:<uuid>`
     */
    #[\NoDiscard]
    public function resolveSummaryBatch(
        array $refs,
        OperationContext $ctx,
        array $activeCapabilities = [],
        ?ResolvedFieldPolicy $fieldPolicy = null,
    ): array {
        $normalizedRefs = [];
        foreach ($refs as $ref) {
            $normalizedRefs[] = $ref instanceof EntityRef
                ? $ref->type->value.':'.$ref->id->value
                : $this->stripUrnPrefix($ref);
        }

        $foundByRef = $this->links->findByExternalEntityRefs(
            accountId: $ctx->accountId->value,
            visibleCompanyIds: $ctx->visibleCompanyIds,
            externalEntityRefs: $normalizedRefs,
        );

        $effectiveCapabilities = $activeCapabilities !== []
            ? $activeCapabilities
            : ($this->capabilitiesResolver !== null ? ($this->capabilitiesResolver)($ctx) : []);
        $hasAccountingSeat = $ctx->hasLicensedAppSlot(AiFinaFederatedModule::TARIFF_SLOT);
        $results = [];

        foreach ($normalizedRefs as $refKey) {
            $link = $foundByRef[$refKey] ?? null;
            if ($link === null) {
                $results[$refKey] = [
                    'entity_ref' => $refKey,
                    'status' => 'not_found',
                    'visible' => false,
                    'summary' => null,
                ];

                continue;
            }

            $requiredPerm = $this->requiredPermissionForType($link->externalEntityType);
            $hasCapability = in_array($requiredPerm, $effectiveCapabilities, true);

            if ($hasAccountingSeat && $hasCapability) {
                $card = [
                    'entity_ref' => $refKey,
                    'title' => sprintf('%s #%s', $this->humanLabel($link->externalEntityType), $link->externalDocNumber),
                    'doc_number' => $link->externalDocNumber,
                    'doc_date' => $link->externalDocDate,
                    'external_status' => $link->externalStatus,
                    'amount' => $link->totalGrossMinor,
                    'total_net_minor' => $link->totalNetMinor,
                    'total_vat_minor' => $link->totalVatMinor,
                    'total_gross_minor' => $link->totalGrossMinor,
                    'currency' => $link->currency,
                    'accounting_account_code' => $link->accountingAccountCode,
                    'redacted' => false,
                ];

                $deeplinkPlacement = $this->deeplinkPlacementForLink($link, $effectiveCapabilities);
                if ($deeplinkPlacement !== null) {
                    $card['deeplink_placement'] = $deeplinkPlacement;
                }

                if ($fieldPolicy !== null && $this->fieldPolicyEnforcer !== null) {
                    $card = $this->fieldPolicyEnforcer->projectRead($fieldPolicy, $card);
                }

                $results[$refKey] = [
                    'entity_ref' => $refKey,
                    'status' => 'ok',
                    'visible' => true,
                    'redacted' => false,
                    'summary' => $card,
                ];

                continue;
            }

            // Anti-oracle ADR-N12 / F1: posting journals and callers without redacted status permission
            // receive the exact same `not_found` payload as missing or foreign-company targets.
            if (! $this->canShowRedactedBadge($link, $ctx)) {
                $results[$refKey] = [
                    'entity_ref' => $refKey,
                    'status' => 'not_found',
                    'visible' => false,
                    'summary' => null,
                ];

                continue;
            }

            // `aifina.invoice` & `aifina.act_reconciliation` may emit a minimal CRM status badge ONLY:
            // no title, no doc number, no amount, no currency, no external status, and no deeplink.
            $redactedSummary = [
                'entity_ref' => $refKey,
                'status' => self::REDACTED_BADGE_KIND,
                'badge_kind' => self::REDACTED_BADGE_KIND,
                'amount' => null,
                'redacted' => true,
            ];
            if ($this->poolOwnerContact !== null && trim($this->poolOwnerContact) !== '') {
                $redactedSummary['pool_owner_contact'] = trim($this->poolOwnerContact);
            }

            $results[$refKey] = [
                'entity_ref' => $refKey,
                'status' => 'redacted_badge',
                'visible' => true,
                'redacted' => true,
                'badge_kind' => self::REDACTED_BADGE_KIND,
                'amount' => null,
                'summary' => $redactedSummary,
            ];
        }

        return $results;
    }

    /**
     * SDK-typed `EntitySummaryItem` projection (omits `not_found` entries per `EntityAccessAdapter` anti-oracle).
     *
     * @param list<EntityRef> $refs
     * @param list<string> $activeCapabilities
     * @return array<string, EntitySummaryItem> Keyed by `EntityRef::toUrn()`
     */
    #[\NoDiscard]
    public function summaries(
        array $refs,
        OperationContext $ctx,
        array $activeCapabilities = [],
        ?ResolvedFieldPolicy $fieldPolicy = null,
    ): array {
        $batch = $this->resolveSummaryBatch($refs, $ctx, $activeCapabilities, $fieldPolicy);
        $foundLinks = $this->links->findByExternalEntityRefs(
            accountId: $ctx->accountId->value,
            visibleCompanyIds: $ctx->visibleCompanyIds,
            externalEntityRefs: array_map(
                static fn (EntityRef $r): string => $r->type->value.':'.$r->id->value,
                $refs,
            ),
        );

        $items = [];
        foreach ($refs as $ref) {
            $shortKey = $ref->type->value.':'.$ref->id->value;
            $resolved = $batch[$shortKey] ?? null;
            $link = $foundLinks[$shortKey] ?? null;
            if ($resolved === null || $link === null || ($resolved['visible'] ?? false) !== true) {
                continue;
            }

            if (($resolved['redacted'] ?? false) === true) {
                $items[$ref->toUrn()] = new EntitySummaryItem(
                    ref: $ref,
                    title: self::REDACTED_BADGE_LABEL,
                    subtitle: null,
                    statusBadge: null,
                    updatedAtIso: self::REDACTED_UPDATED_AT_ISO,
                    aclVersion: max(0, $ctx->policyEpoch),
                    redactedBadge: true,
                );

                continue;
            }

            $updatedIso = $link->lastSyncedAt->format('Y-m-d\TH:i:s\Z');

            $summaryMap = is_array($resolved['summary'] ?? null) ? $resolved['summary'] : [];
            $amountText = array_key_exists('total_gross_minor', $summaryMap) && is_int($summaryMap['total_gross_minor'])
                ? sprintf('%d %s', $summaryMap['total_gross_minor'], $link->currency)
                : null;

            $items[$ref->toUrn()] = new EntitySummaryItem(
                ref: $ref,
                title: (string) ($summaryMap['title'] ?? sprintf('iFina #%s', $link->externalDocNumber)),
                subtitle: $amountText,
                statusBadge: $link->externalStatus,
                updatedAtIso: $updatedIso,
                aclVersion: max(0, $ctx->policyEpoch),
                redactedBadge: false,
            );
        }

        return $items;
    }

    /**
     * @param list<EntityAccessRequestItem> $items
     * @param list<string> $activeCapabilities
     * @return array<string, EntityAccessDecision> Keyed by `EntityRef::toUrn()`
     */
    #[\NoDiscard]
    public function resolveAccess(array $items, OperationContext $ctx, array $activeCapabilities = []): array
    {
        $shortRefs = array_map(
            static fn (EntityAccessRequestItem $item): string => $item->type->value.':'.$item->id->value,
            $items,
        );
        $foundByRef = $this->links->findByExternalEntityRefs(
            accountId: $ctx->accountId->value,
            visibleCompanyIds: $ctx->visibleCompanyIds,
            externalEntityRefs: $shortRefs,
        );

        $effectiveCapabilities = $activeCapabilities !== []
            ? $activeCapabilities
            : ($this->capabilitiesResolver !== null ? ($this->capabilitiesResolver)($ctx) : []);
        $hasSeat = $ctx->hasLicensedAppSlot(AiFinaFederatedModule::TARIFF_SLOT);
        $decisions = [];

        foreach ($items as $item) {
            $itemRef = new EntityRef($item->type, $item->id);
            $shortKey = $item->type->value.':'.$item->id->value;
            $link = $foundByRef[$shortKey] ?? null;
            if ($link === null || ! $hasSeat) {
                $decisions[$itemRef->toUrn()] = EntityAccessDecision::hidden($item->type, $item->id);

                continue;
            }

            $requiredPerm = $this->requiredPermissionForType($link->externalEntityType);
            if (! in_array($requiredPerm, $effectiveCapabilities, true)) {
                $decisions[$itemRef->toUrn()] = EntityAccessDecision::hidden($item->type, $item->id);

                continue;
            }

            $decisions[$itemRef->toUrn()] = new EntityAccessDecision(
                type: $item->type,
                id: $item->id,
                visible: true,
                allowedActions: ['view'],
                aclVersion: max(0, $ctx->policyEpoch),
                lifecycleState: $link->externalStatus,
                principalGroupUrn: 'urn:flex:company:'.$link->companyId,
            );
        }

        return $decisions;
    }

    /**
     * @param list<EntityRef> $refs
     * @param list<string> $activeCapabilities
     * @return array<string, bool>
     */
    #[\NoDiscard]
    public function exists(array $refs, OperationContext $ctx, array $activeCapabilities = []): array
    {
        $effectiveCapabilities = $activeCapabilities !== []
            ? $activeCapabilities
            : ($this->capabilitiesResolver !== null ? ($this->capabilitiesResolver)($ctx) : []);
        $hasSeat = $ctx->hasLicensedAppSlot(AiFinaFederatedModule::TARIFF_SLOT);

        $queryableShortRefs = [];
        $allowedByUrn = [];
        foreach ($refs as $ref) {
            $typeKey = $ref->type->value;
            $requiredPerm = $this->requiredPermissionForType($typeKey);
            $authorized = $hasSeat && in_array($requiredPerm, $effectiveCapabilities, true);
            $canExpose = $authorized || $this->canShowRedactedBadge($typeKey, $ctx);
            $allowedByUrn[$ref->toUrn()] = $canExpose;
            if (! $canExpose) {
                continue;
            }
            $queryableShortRefs[] = $typeKey.':'.$ref->id->value;
        }

        $found = $queryableShortRefs !== []
            ? $this->links->findByExternalEntityRefs(
                accountId: $ctx->accountId->value,
                visibleCompanyIds: $ctx->visibleCompanyIds,
                externalEntityRefs: $queryableShortRefs,
            )
            : [];

        $map = [];
        foreach ($refs as $ref) {
            if (($allowedByUrn[$ref->toUrn()] ?? false) !== true) {
                $map[$ref->toUrn()] = false;

                continue;
            }
            $shortKey = $ref->type->value.':'.$ref->id->value;
            $map[$ref->toUrn()] = isset($found[$shortKey]);
        }

        return $map;
    }

    /**
     * Inspects 5-year Russian Federal Law 402-FZ Art. 29 statutory retention holds (`1825` days).
     *
     * @param list<ExternalEntityLink> $links
     * @return list<PurgeBlocker>
     */
    #[\NoDiscard]
    public function inspectStatutoryPurgeBlockers(array $links): array
    {
        $blockers = [];
        foreach ($links as $link) {
            if ($link->externalStatus === 'voided' || $link->externalStatus === 'draft') {
                continue;
            }
            $retainUntil = $link->lastSyncedAt->modify(sprintf('+%d days', self::STATUTORY_RETENTION_DAYS_402FZ));
            $blockers[] = new PurgeBlocker(
                blockerCode: 'aifina.statutory_hold_402fz',
                reason: sprintf('Primary accounting document %s is under 5-year 402-FZ statutory retention.', $link->externalEntityRef()),
                retainUntil: $retainUntil,
                blockingEntityRef: EntityRef::of($link->externalEntityType, $link->externalEntityId),
            );
        }

        return $blockers;
    }

    /**
     * @param array<string, mixed> $payload
     */
    #[\NoDiscard]
    public function canonicalizeSummary(array $payload): string
    {
        return $this->canonicalizer->canonicalizeValue($payload, true);
    }

    private function canShowRedactedBadge(ExternalEntityLink|string $typeOrLink, OperationContext $ctx): bool
    {
        $typeKey = $typeOrLink instanceof ExternalEntityLink ? $typeOrLink->externalEntityType : $typeOrLink;
        if ($typeKey === 'aifina.posting_journal') {
            return false;
        }

        if (! $this->allowRedactedBadgeWithoutSeat) {
            return false;
        }

        if ($this->redactedStatusAuthorizer !== null) {
            return ($this->redactedStatusAuthorizer)($ctx, $typeKey) === true;
        }

        return true;
    }

    private function requiredPermissionForType(string $typeKey): string
    {
        return match ($typeKey) {
            'aifina.posting_journal' => 'aifina.ledger.read',
            default => 'aifina.reconciliation.read',
        };
    }

    private function humanLabel(string $typeKey): string
    {
        return match ($typeKey) {
            'aifina.invoice' => 'Счёт учёта iFina',
            'aifina.act_reconciliation' => 'Акт сверки iFina',
            default => 'Проводка iFina',
        };
    }

    /**
     * Resolves a unique, authorized entity-card tab placement under the strict v1 adapter.
     * Returns `null` for unknown targets, missing capabilities, version mismatch, closed F1 placements,
     * or ambiguous multiple matches — never falls back to `aifina_company_reconciliation_tab`.
     *
     * @param list<string> $effectiveCapabilities
     */
    private function deeplinkPlacementForLink(ExternalEntityLink $link, array $effectiveCapabilities): ?string
    {
        $strippedRef = $this->stripUrnPrefix($link->localEntityRef);
        $parts = explode(':', $strippedRef, 2);
        if (count($parts) !== 2) {
            return null;
        }
        [$localEntityType, $localEntityId] = $parts;
        if (preg_match('/^[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*$/D', $localEntityType) !== 1) {
            return null;
        }
        if (trim($localEntityId) === '' || preg_match('/\s/', $localEntityId) === 1) {
            return null;
        }

        try {
            $manifest = $this->federatedModule->readManifestJson();
            $schemaVersion = isset($manifest['manifest_schema_version']) && is_string($manifest['manifest_schema_version'])
                ? $manifest['manifest_schema_version']
                : '';
            $this->federatedModule->assertAdapterV1Versions(
                manifestSchemaVersion: $schemaVersion,
                adapterVersion: $this->adapterVersion,
                uiSchemaVersion: $this->uiSchemaVersion,
                transportVersion: $this->transportVersion,
            );
            $placements = $this->federatedModule->placements();
        } catch (DomainProblem) {
            return null;
        }

        $matches = [];
        foreach ($placements as $placement) {
            if ($placement->slot !== PlacementSlot::ENTITY_CARD_TAB) {
                continue;
            }
            if (! in_array($localEntityType, $placement->targetEntityTypes, true)) {
                continue;
            }
            if ($this->f1ReadOnlyProfile && ! in_array($placement->placementId, AiFinaFederatedModule::F1_ENABLED_PLACEMENT_CODES, true)) {
                continue;
            }
            if ($placement->requiredPermission === null || ! in_array($placement->requiredPermission, $effectiveCapabilities, true)) {
                continue;
            }
            $matches[] = $placement->placementId;
        }

        return count($matches) === 1 ? $matches[0] : null;
    }

    private function stripUrnPrefix(string $raw): string
    {
        return str_starts_with($raw, 'urn:flex:entity:')
            ? substr($raw, strlen('urn:flex:entity:'))
            : $raw;
    }
}
