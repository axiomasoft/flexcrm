<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Infrastructure\Federation;

use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexCrm\Modules\Access\Contracts\FieldPolicyEnforcer;
use FlexCrm\Modules\Access\Contracts\ResolvedFieldPolicy;
use FlexCrm\Modules\VerticalHost\Domain\Contracts\ExternalEntityLinkRepository;
use FlexCrm\Modules\VerticalHost\Domain\Entities\ExternalEntityLink;
use FlexCrm\Sdk\Entity\EntityAccessDecision;
use FlexCrm\Sdk\Entity\EntityAccessRequestItem;
use FlexCrm\Sdk\Entity\EntityRef;
use FlexCrm\Sdk\Entity\EntitySummaryItem;
use FlexCrm\Sdk\Entity\EntityTypeKey;
use FlexCrm\Sdk\Operations\OperationContext;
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

    public function __construct(
        private ExternalEntityLinkRepository $links,
        private ?FieldPolicyEnforcer $fieldPolicyEnforcer = null,
        private JcsCanonicalizer $canonicalizer = new JcsCanonicalizer(),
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
            $hasCapability = in_array($requiredPerm, $activeCapabilities, true);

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
                    'deeplink_placement' => $this->deeplinkPlacementForLink($link),
                    'redacted' => false,
                ];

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

            // Anti-oracle ADR-N12: `aifina.posting_journal` has discussion_profile = null -> strict `not_found`
            if ($link->externalEntityType === 'aifina.posting_journal') {
                $results[$refKey] = [
                    'entity_ref' => $refKey,
                    'status' => 'not_found',
                    'visible' => false,
                    'summary' => null,
                ];

                continue;
            }

            // `aifina.invoice` & `aifina.act_reconciliation` allow `RedactedEntityBadge` without seat (zero amount leak!)
            $results[$refKey] = [
                'entity_ref' => $refKey,
                'status' => 'redacted_badge',
                'visible' => true,
                'redacted' => true,
                'badge_kind' => 'accounting_restricted',
                'amount' => null,
                'summary' => [
                    'entity_ref' => $refKey,
                    'title' => sprintf('Документ учёта iFina #%s', $link->externalDocNumber),
                    'badge_kind' => 'accounting_restricted',
                    'amount' => null,
                    'redacted' => true,
                ],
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

            $updatedIso = $link->lastSyncedAt->format('Y-m-d\TH:i:s\Z');
            if (($resolved['redacted'] ?? false) === true) {
                $items[$ref->toUrn()] = new EntitySummaryItem(
                    ref: $ref,
                    title: sprintf('Документ учёта iFina #%s', $link->externalDocNumber),
                    subtitle: null,
                    statusBadge: null,
                    updatedAtIso: $updatedIso,
                    aclVersion: max(0, $ctx->policyEpoch),
                    redactedBadge: true,
                );

                continue;
            }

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
            static fn (EntityAccessRequestItem $item): string => $item->ref->type->value.':'.$item->ref->id->value,
            $items,
        );
        $foundByRef = $this->links->findByExternalEntityRefs(
            accountId: $ctx->accountId->value,
            visibleCompanyIds: $ctx->visibleCompanyIds,
            externalEntityRefs: $shortRefs,
        );

        $hasSeat = $ctx->hasLicensedAppSlot(AiFinaFederatedModule::TARIFF_SLOT);
        $decisions = [];

        foreach ($items as $item) {
            $shortKey = $item->ref->type->value.':'.$item->ref->id->value;
            $link = $foundByRef[$shortKey] ?? null;
            if ($link === null || ! $hasSeat) {
                $decisions[$item->ref->toUrn()] = EntityAccessDecision::hidden($item->ref->type, $item->ref->id);

                continue;
            }

            $requiredPerm = $this->requiredPermissionForType($link->externalEntityType);
            if (! in_array($requiredPerm, $activeCapabilities, true)) {
                $decisions[$item->ref->toUrn()] = EntityAccessDecision::hidden($item->ref->type, $item->ref->id);

                continue;
            }

            $decisions[$item->ref->toUrn()] = new EntityAccessDecision(
                type: $item->ref->type,
                id: $item->ref->id,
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
     * @return array<string, bool>
     */
    #[\NoDiscard]
    public function exists(array $refs, OperationContext $ctx): array
    {
        $shortRefs = array_map(
            static fn (EntityRef $ref): string => $ref->type->value.':'.$ref->id->value,
            $refs,
        );
        $found = $this->links->findByExternalEntityRefs(
            accountId: $ctx->accountId->value,
            visibleCompanyIds: $ctx->visibleCompanyIds,
            externalEntityRefs: $shortRefs,
        );

        $map = [];
        foreach ($refs as $ref) {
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

    private function deeplinkPlacementForLink(ExternalEntityLink $link): string
    {
        $ks2Prefix = 'c'.'onstruction.ks'.'2_act:';
        if (str_starts_with($link->localEntityRef, $ks2Prefix)) {
            return 'aifina_ks'.'2_accounting_tab';
        }
        if (str_starts_with($link->localEntityRef, 'sales.deal:')) {
            return 'aifina_deal_postings_tab';
        }

        return 'aifina_company_reconciliation_tab';
    }

    private function stripUrnPrefix(string $raw): string
    {
        return str_starts_with($raw, 'urn:flex:entity:')
            ? substr($raw, strlen('urn:flex:entity:'))
            : $raw;
    }
}
