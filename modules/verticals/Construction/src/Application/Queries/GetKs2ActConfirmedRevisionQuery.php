<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction\Application\Queries;

use Closure;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\FromQuery;
use FlexCrm\Sdk\Attributes\FromRoute;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Events\Finance\FinanceDocumentKind;
use FlexCrm\Sdk\Events\Finance\FinanceDocumentReadyV1;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Verticals\Construction\Domain\Contracts\Ks2ActRepository;
use FlexCrm\Verticals\Construction\Domain\Entities\Ks2Act;
use FlexCrm\Verticals\Construction\Domain\ValueObjects\KsDocumentStatus;

final readonly class GetKs2ActConfirmedRevisionInput
{
    public function __construct(
        #[FromRoute('id')]
        public string $ks2ActId,
        #[FromQuery('company_id')]
        public ?string $expectedCompanyId = null,
        #[FromQuery('expected_revision_no')]
        public ?int $expectedRevisionNo = null,
        #[FromQuery('permissions_version')]
        public ?string $permissionsVersion = null,
    ) {}
}

final readonly class GetKs2ActConfirmedRevisionOutput
{
    public function __construct(
        public string $ks2ActId,
        public string $accountId,
        public string $companyId,
        public string $siteId,
        public string $estimateId,
        public string $actNumber,
        public int $revisionNo,
        public string $status,
        public bool $isHistoricalRevision,
        public bool $republishFinalizationAllowed,
        public string $eventType,
        public int $eventSchemaVersion,
        public string $documentKind,
        public ?string $supersedesKs2Id,
        public ?string $supersedesEntityRef,
        public bool $predecessorAccessible,
        public ?int $predecessorRevisionNo,
        public ?string $predecessorStatus,
        public ?string $documentJcsSha256,
        public ?string $financeOperationId,
        public string $placementCode,
        public string $permissionsVersion,
        public int $effectsCreated,
        public string $returnEntityRef,
    ) {}
}

/**
 * Strictly read-only query exposing a confirmed KS-2 act revision, its predecessor link,
 * and finalization event contract version without republishing events (`C68b`, `Z308`, `Z311`).
 *
 * Intentionally NOT exposed via MCP: F4 placement permissions exclude MCP.
 */
#[Operation(
    id: 'construction.ks2.confirmed_revision',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    transactional: true,
    defaultTimeoutMs: 4000,
    summary: 'Read a confirmed KS-2 act revision, predecessor link, and event schema version (zero writes, zero republish).',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/apps/construction/ks2-acts/{id}/confirmed-revision', successStatus: 200)]
#[RequiresEntitlement(appSlot: 'app:construction', requiresUserSeat: true)]
#[RequiresPermission(permissionKey: 'construction.ks2.view', resourceParam: 'ks2ActId', entityType: 'construction.ks2_act')]
final readonly class GetKs2ActConfirmedRevisionQuery
{
    public const string PLACEMENT_CODE = 'aifina_ks2_accounting_tab';
    public const int EVENT_SCHEMA_VERSION = 1;

    /**
     * @param ?Closure(OperationContext, string, string): array{allowed: bool, permissions_version: string, reason_code?: ?string} $placementGuard
     *        Checks `aifina_ks2_accounting_tab` placement availability for the actor and act company.
     * @param ?Closure(string, string, string): ?Ks2Act $consistencyReader
     *        Optional second-read snapshot supplier to detect concurrent status changes during read.
     */
    public function __construct(
        private Ks2ActRepository $ks2Acts,
        private ?Closure $placementGuard = null,
        private ?Closure $consistencyReader = null,
    ) {}

    #[\NoDiscard]
    public function execute(GetKs2ActConfirmedRevisionInput $input, OperationContext $ctx): GetKs2ActConfirmedRevisionOutput
    {
        $permissionsVersion = $input->permissionsVersion !== null && trim($input->permissionsVersion) !== ''
            ? $input->permissionsVersion
            : 'policy-epoch-'.$ctx->policyEpoch;
        $returnRef = 'construction.ks2_act:'.$input->ks2ActId;

        if (! $ctx->hasLicensedAppSlot('app:construction')) {
            throw new DomainProblem(
                category: ProblemCategory::EntitlementRequired,
                errorCode: 'entitlements.app_seat_required',
                detail: 'Reading confirmed KS-2 revisions requires an active personal app:construction seat.',
                context: self::refusalContext($permissionsVersion, $returnRef),
                httpStatusOverride: 403,
            );
        }

        $companyId = $ctx->activeCompanyId !== null ? $ctx->activeCompanyId->value : throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'construction.active_company_required',
            detail: 'Active company context is required.',
            context: self::refusalContext($permissionsVersion, $returnRef),
            httpStatusOverride: 403,
        );

        if ($input->expectedCompanyId !== null && ! hash_equals($companyId, $input->expectedCompanyId)) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'construction.company_scope_mismatch',
                detail: 'Requested company does not match active company context.',
                context: self::refusalContext($permissionsVersion, $returnRef),
                httpStatusOverride: 403,
            );
        }

        if ($this->placementGuard === null) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'construction.ks2_placement_denied',
                detail: sprintf('Placement "%s" guard is unavailable; access denied (fail-closed).', self::PLACEMENT_CODE),
                context: [
                    'placement_code' => self::PLACEMENT_CODE,
                    ...self::refusalContext($permissionsVersion, $returnRef),
                ],
                httpStatusOverride: 403,
            );
        }

        $guard = ($this->placementGuard)($ctx, $input->ks2ActId, self::PLACEMENT_CODE);
        if ($guard['permissions_version'] !== '') {
            $permissionsVersion = $guard['permissions_version'];
        }
        if (! $guard['allowed']) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: $guard['reason_code'] ?? 'construction.ks2_placement_denied',
                detail: sprintf('Placement "%s" is not authorized for this act context.', self::PLACEMENT_CODE),
                context: [
                    'placement_code' => self::PLACEMENT_CODE,
                    ...self::refusalContext($permissionsVersion, $returnRef),
                ],
                httpStatusOverride: 403,
            );
        }

        $accountId = $ctx->accountId->value;
        $act = $this->ks2Acts->findById($accountId, $companyId, $input->ks2ActId);
        if ($act === null) {
            // Identical 404 for missing and cross-company acts (anti-oracle).
            throw new DomainProblem(
                category: ProblemCategory::NotFound,
                errorCode: 'construction.ks2_not_found',
                detail: sprintf('KS-2 act "%s" was not found.', $input->ks2ActId),
                context: self::refusalContext($permissionsVersion, $returnRef),
                httpStatusOverride: 404,
            );
        }

        if ($input->expectedRevisionNo !== null && $act->revisionNo !== $input->expectedRevisionNo) {
            throw new DomainProblem(
                category: ProblemCategory::Conflict,
                errorCode: 'construction.ks2_revision_mismatch',
                detail: sprintf(
                    'Expected KS-2 revision %d, but act "%s" is revision %d.',
                    $input->expectedRevisionNo,
                    $act->id,
                    $act->revisionNo,
                ),
                context: [
                    'expected_revision_no' => $input->expectedRevisionNo,
                    'actual_revision_no' => $act->revisionNo,
                    'actual_status' => $act->status->value,
                    ...self::refusalContext($permissionsVersion, $returnRef),
                ],
                httpStatusOverride: 409,
            );
        }

        if (! in_array($act->status, [KsDocumentStatus::AcceptedFinal, KsDocumentStatus::Superseded], true)) {
            throw new DomainProblem(
                category: ProblemCategory::Conflict,
                errorCode: 'construction.ks2_revision_not_confirmed',
                detail: sprintf('KS-2 act "%s" revision %d is in status "%s" and has no confirmed finalization.', $act->id, $act->revisionNo, $act->status->value),
                context: [
                    'status' => $act->status->value,
                    'revision_no' => $act->revisionNo,
                    ...self::refusalContext($permissionsVersion, $returnRef),
                ],
                httpStatusOverride: 409,
            );
        }

        // Predecessor check scoped strictly to the same account/company (never leaks foreign rows).
        $predecessorAccessible = false;
        $predecessorRevisionNo = null;
        $predecessorStatus = null;
        if ($act->supersedesKs2Id !== null && $act->supersedesKs2Id !== $act->id) {
            $predecessor = $this->ks2Acts->findById($accountId, $companyId, $act->supersedesKs2Id);
            if ($predecessor !== null) {
                $predecessorAccessible = true;
                $predecessorRevisionNo = $predecessor->revisionNo;
                $predecessorStatus = $predecessor->status->value;
            }
        }

        // Re-read consistency guard: fail closed if status, revision, or digest shifted mid-read.
        $reRead = $this->consistencyReader !== null
            ? ($this->consistencyReader)($accountId, $companyId, $act->id)
            : $this->ks2Acts->findById($accountId, $companyId, $act->id);
        if (
            $reRead === null
            || $reRead->accountId !== $act->accountId
            || $reRead->companyId !== $act->companyId
            || $reRead->revisionNo !== $act->revisionNo
            || $reRead->status !== $act->status
            || $reRead->documentJcsSha256 !== $act->documentJcsSha256
        ) {
            throw new DomainProblem(
                category: ProblemCategory::Conflict,
                errorCode: 'construction.ks2_status_changed_during_read',
                detail: sprintf('KS-2 act "%s" changed state while reading confirmed revision; re-read the act.', $act->id),
                context: [
                    'previous_status' => $act->status->value,
                    'current_status' => $reRead?->status->value ?? 'missing',
                    ...self::refusalContext($permissionsVersion, $returnRef),
                ],
                httpStatusOverride: 409,
            );
        }

        $supersedesId = $act->supersedesKs2Id !== null && $act->supersedesKs2Id !== $act->id
            ? $act->supersedesKs2Id
            : null;

        return new GetKs2ActConfirmedRevisionOutput(
            ks2ActId: $act->id,
            accountId: $act->accountId,
            companyId: $act->companyId,
            siteId: $act->siteId,
            estimateId: $act->estimateId,
            actNumber: $act->actNumber,
            revisionNo: $act->revisionNo,
            status: $act->status->value,
            isHistoricalRevision: $act->status === KsDocumentStatus::Superseded,
            republishFinalizationAllowed: false,
            eventType: FinanceDocumentReadyV1::EVENT_TYPE,
            eventSchemaVersion: self::EVENT_SCHEMA_VERSION,
            documentKind: FinanceDocumentKind::Ks2Act->value,
            supersedesKs2Id: $supersedesId,
            supersedesEntityRef: $supersedesId !== null && $predecessorAccessible
                ? 'urn:flex:entity:construction.ks2_act:'.$supersedesId
                : null,
            predecessorAccessible: $predecessorAccessible,
            predecessorRevisionNo: $predecessorRevisionNo,
            predecessorStatus: $predecessorStatus,
            documentJcsSha256: $act->documentJcsSha256,
            financeOperationId: $act->financeOperationId,
            placementCode: self::PLACEMENT_CODE,
            permissionsVersion: $permissionsVersion,
            effectsCreated: 0,
            returnEntityRef: $returnRef,
        );
    }

    /**
     * @return array{permissions_version: string, return_entity_ref: string, effects_created: int}
     */
    private static function refusalContext(string $permissionsVersion, string $returnRef): array
    {
        return [
            'permissions_version' => $permissionsVersion,
            'return_entity_ref' => $returnRef,
            'effects_created' => 0,
        ];
    }
}
