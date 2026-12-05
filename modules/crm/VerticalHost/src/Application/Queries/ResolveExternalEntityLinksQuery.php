<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Application\Queries;

use Closure;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Access\Contracts\FieldPolicyEnforcer;
use FlexCrm\Modules\Access\Contracts\ResolvedFieldPolicy;
use FlexCrm\Modules\VerticalHost\Domain\Contracts\ExternalEntityLinkRepository;
use FlexCrm\Modules\VerticalHost\Domain\Entities\ExternalEntityLink;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\ExposeWire;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Operations\OperationContext;

#[Operation(
    id: 'vertical_host.sibling.resolve_entity_links',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    transactional: false,
    defaultTimeoutMs: 2000,
    summary: 'Resolve external sibling accounting EntityRef links and RedactedEntityBadge previews.',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/vertical-host/sibling/entity-links/resolve', successStatus: 200)]
#[ExposeWire(path: '/internal/v1/crm/sibling/resolve-entity-links', allowedCallers: ['crm', 'files', 'messenger', 'ai'], mutation: false)]
final readonly class ResolveExternalEntityLinksQuery
{
    private const string TARIFF_SLOT_ACCOUNTING = 'app:accounting';

    /**
     * @param ?Closure(OperationContext): list<string> $capabilitiesResolver
     * @param ?Closure(OperationContext): ?ResolvedFieldPolicy $fieldPolicyResolver
     */
    public function __construct(
        private ExternalEntityLinkRepository $links,
        private ?FieldPolicyEnforcer $fieldPolicyEnforcer = null,
        private ?Closure $capabilitiesResolver = null,
        private ?Closure $fieldPolicyResolver = null,
        private JcsCanonicalizer $canonicalizer = new JcsCanonicalizer(),
    ) {}

    #[\NoDiscard]
    public function execute(ResolveExternalEntityLinksInput $input, OperationContext $ctx): ResolveExternalEntityLinksOutput
    {
        $accountId = $ctx->accountId->value;
        $companyId = $ctx->activeCompanyId?->value;
        if ($companyId === null && $ctx->visibleCompanyIds !== []) {
            $companyId = $ctx->visibleCompanyIds[0];
        }
        $activeCapabilities = $this->capabilitiesResolver !== null ? ($this->capabilitiesResolver)($ctx) : [];
        $fieldPolicy = $this->fieldPolicyResolver !== null ? ($this->fieldPolicyResolver)($ctx) : null;

        $targetRefs = $input->externalEntityRefs;
        if ($input->localEntityRef !== null && $input->localEntityRef !== '') {
            if ($companyId === null) {
                throw new DomainProblem(
                    category: ProblemCategory::Authorization,
                    errorCode: 'vertical_host.active_company_required',
                    detail: 'Resolving a local entity link requires a company proof. Refusing to query with the account id.',
                    httpStatusOverride: 403,
                );
            }
            $linked = $this->links->findByLocalEntityRef($accountId, $companyId, $input->localEntityRef);
            foreach ($linked as $link) {
                $targetRefs[] = $link->externalEntityRef();
            }
        }

        $targetRefs = array_values(array_unique(array_map(
            static fn (string $r): string => str_starts_with($r, 'urn:flex:entity:') ? substr($r, strlen('urn:flex:entity:')) : $r,
            $targetRefs,
        )));

        if ($targetRefs === []) {
            return new ResolveExternalEntityLinksOutput([], [], 0);
        }

        $foundByRef = $this->links->findByExternalEntityRefs($accountId, $ctx->visibleCompanyIds, $targetRefs);
        $hasSeat = $ctx->hasLicensedAppSlot(self::TARIFF_SLOT_ACCOUNTING);

        $resolvedRefs = [];
        $jsonSummaries = [];

        foreach ($targetRefs as $refKey) {
            $link = $foundByRef[$refKey] ?? null;
            if ($link === null) {
                $jsonSummaries[] = $this->canonicalizer->canonicalizeValue([
                    'entity_ref' => $refKey,
                    'status' => 'not_found',
                    'visible' => false,
                    'summary' => null,
                ], true);

                continue;
            }

            $requiredPerm = $link->externalEntityType === 'aifina.posting_journal'
                ? 'aifina.ledger.read'
                : 'aifina.reconciliation.read';

            if ($hasSeat && in_array($requiredPerm, $activeCapabilities, true)) {
                $card = $this->buildAuthorizedCard($link);
                if ($fieldPolicy !== null && $this->fieldPolicyEnforcer !== null) {
                    $card = $this->fieldPolicyEnforcer->projectRead($fieldPolicy, $card);
                }
                $resolvedRefs[] = $refKey;
                $jsonSummaries[] = $this->canonicalizer->canonicalizeValue([
                    'entity_ref' => $refKey,
                    'status' => 'ok',
                    'visible' => true,
                    'redacted' => false,
                    'summary' => $card,
                ], true);

                continue;
            }

            if ($link->externalEntityType === 'aifina.posting_journal') {
                $jsonSummaries[] = $this->canonicalizer->canonicalizeValue([
                    'entity_ref' => $refKey,
                    'status' => 'not_found',
                    'visible' => false,
                    'summary' => null,
                ], true);

                continue;
            }

            $resolvedRefs[] = $refKey;
            $jsonSummaries[] = $this->canonicalizer->canonicalizeValue([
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
            ], true);
        }

        return new ResolveExternalEntityLinksOutput(
            externalEntityRefs: $resolvedRefs,
            summaryPayloadsJson: $jsonSummaries,
            totalCount: count($resolvedRefs),
        );
    }

    /**
     * @return array<string, int|string|bool|null>
     */
    private function buildAuthorizedCard(ExternalEntityLink $link): array
    {
        return [
            'entity_ref' => $link->externalEntityRef(),
            'doc_number' => $link->externalDocNumber,
            'doc_date' => $link->externalDocDate,
            'external_status' => $link->externalStatus,
            'amount' => $link->totalGrossMinor,
            'total_net_minor' => $link->totalNetMinor,
            'total_vat_minor' => $link->totalVatMinor,
            'total_gross_minor' => $link->totalGrossMinor,
            'currency' => $link->currency,
            'accounting_account_code' => $link->accountingAccountCode,
            'local_entity_ref' => $link->localEntityRef,
            'redacted' => false,
        ];
    }
}
