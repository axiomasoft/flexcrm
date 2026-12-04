<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction\Application\Actions;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Database\ExternalIoGuard;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\FromRoute;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Verticals\Construction\Domain\Contracts\Fns691XmlBuilder;
use FlexCrm\Verticals\Construction\Domain\Contracts\Ks2ActRepository;
use FlexCrm\Verticals\Construction\Domain\Contracts\SiteRepository;
use Illuminate\Database\ConnectionInterface;

final readonly class DispatchKs2Edo691Input
{
    public function __construct(
        #[FromRoute('id')]
        public string $ks2ActId,
        public string $sellerInn,
        public string $sellerName,
        public string $buyerInn,
        public string $buyerName,
        public string $edoSenderId,
        public string $edoReceiverId,
        public ?string $sellerKpp = null,
        public ?string $buyerKpp = null,
    ) {}
}

final readonly class DispatchKs2Edo691Output
{
    public function __construct(
        public string $ks2ActId,
        public string $status,
        public string $edoPackageId,
        public ?string $signedXmlFileId,
        public string $xmlSha256,
    ) {}
}

#[Operation(
    id: 'construction.ks2.dispatch_edo',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::NONE,
    transactional: false,
    defaultTimeoutMs: 12000,
    summary: 'Generate FNS 691@ XML and dispatch KS-2 act via Proxyma EDO (S04/S05).',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/apps/construction/ks2-acts/{id}/dispatch-edo', successStatus: 200)]
#[RequiresEntitlement(appSlot: 'app:construction', requiresUserSeat: true)]
#[RequiresPermission(permissionKey: 'construction.ks2.dispatch_edo', resourceParam: 'ks2ActId', entityType: 'construction.ks2_act')]
final readonly class DispatchKs2Edo691Action
{
    /**
     * @param ?Closure(string, string, string): array{edo_package_id: string, signed_xml_file_id: ?string} $proxymaDispatcher
     *        Dispatches `(operationId, ks2ActId, xml691)` via Proxyma in Tx0
     * @param ?Closure(Closure(): mixed): mixed $txRunner Optional Tx1 wrapper
     * @param ?Closure(): DateTimeImmutable $clock
     */
    public function __construct(
        private Ks2ActRepository $ks2Acts,
        private SiteRepository $sites,
        private Fns691XmlBuilder $xmlBuilder,
        private ?ConnectionInterface $db = null,
        private ?Closure $proxymaDispatcher = null,
        private ?Closure $txRunner = null,
        private ?Closure $clock = null,
    ) {}

    #[\NoDiscard]
    public function execute(DispatchKs2Edo691Input $input, OperationContext $ctx): DispatchKs2Edo691Output
    {
        if (! $ctx->hasLicensedAppSlot('app:construction')) {
            throw new DomainProblem(
                category: ProblemCategory::EntitlementRequired,
                errorCode: 'entitlements.app_seat_required',
                detail: 'Dispatching KS-2 EDO 691@ requires an active personal app:construction seat.',
                httpStatusOverride: 403,
            );
        }

        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'construction.active_company_required',
            detail: 'Active company context is required.',
        );

        // S04: Proxyma remote EDO I/O must execute outside any DB transaction.
        if ($this->db !== null) {
            ExternalIoGuard::assertOutsideTransaction($this->db, 'construction.dispatch_edo_691.tx0');
        }

        $act = $this->ks2Acts->findById($ctx->accountId->value, $companyId, $input->ks2ActId);
        if ($act === null) {
            throw new DomainProblem(
                category: ProblemCategory::NotFound,
                errorCode: 'construction.ks2_not_found',
                detail: sprintf('KS-2 act "%s" was not found.', $input->ks2ActId),
            );
        }

        $site = $this->sites->findById($ctx->accountId->value, $companyId, $act->siteId);
        if ($site === null) {
            throw new DomainProblem(
                category: ProblemCategory::NotFound,
                errorCode: 'construction.site_not_found',
                detail: sprintf('Construction site "%s" was not found.', $act->siteId),
            );
        }

        $lines = $this->ks2Acts->listLines($ctx->accountId->value, $companyId, $act->id);
        $xml = $this->xmlBuilder->buildXml($act, $lines, $site, [
            'seller_inn' => $input->sellerInn,
            'seller_kpp' => $input->sellerKpp,
            'seller_name' => $input->sellerName,
            'buyer_inn' => $input->buyerInn,
            'buyer_kpp' => $input->buyerKpp,
            'buyer_name' => $input->buyerName,
            'edo_sender_id' => $input->edoSenderId,
            'edo_receiver_id' => $input->edoReceiverId,
        ]);

        $xmlSha256 = hash('sha256', $xml);
        $now = $this->clock !== null ? ($this->clock)() : new DateTimeImmutable('now', new DateTimeZone('UTC'));

        // S05 Tx1: Persist dispatch intent (`finance_operation_id` + `pending:<opId>`) BEFORE remote Proxyma I/O.
        // If a completed dispatch already exists, reconcile and return without re-dispatching.
        $persistIntentFn = function () use ($ctx, $companyId, $act, $now): array {
            $locked = $this->ks2Acts->findById($ctx->accountId->value, $companyId, $act->id, forUpdate: true) ?? $act;
            if ($locked->edoPackageId !== null && ! str_starts_with($locked->edoPackageId, 'pending:')) {
                return [$locked, $locked->financeOperationId ?? $ctx->operationId->value, true];
            }

            $intentOpId = $locked->financeOperationId ?? $ctx->operationId->value;
            $pendingPackageId = 'pending:'.$intentOpId;
            if ($locked->financeOperationId !== $intentOpId || $locked->edoPackageId !== $pendingPackageId) {
                $intentAct = $locked->withEdoDispatchIntent($intentOpId, $pendingPackageId, $now);
                $this->ks2Acts->save($intentAct);
                $locked = $intentAct;
            }

            return [$locked, $intentOpId, false];
        };

        /** @var array{0: \FlexCrm\Verticals\Construction\Domain\Entities\Ks2Act, 1: string, 2: bool} $intentOutcome */
        $intentOutcome = $this->txRunner !== null
            ? ($this->txRunner)($persistIntentFn)
            : $persistIntentFn();
        [$intentAct, $intentOperationId, $alreadyDispatched] = $intentOutcome;

        if ($alreadyDispatched && $intentAct->edoPackageId !== null) {
            return new DispatchKs2Edo691Output(
                ks2ActId: $intentAct->id,
                status: $intentAct->status->value,
                edoPackageId: $intentAct->edoPackageId,
                signedXmlFileId: $intentAct->signedXmlFileId,
                xmlSha256: $xmlSha256,
            );
        }

        // S04: Remote Proxyma EDO dispatch strictly outside any DB transaction, keyed by persisted S05 operationId.
        if ($this->db !== null) {
            ExternalIoGuard::assertOutsideTransaction($this->db, 'construction.dispatch_edo_691.tx0_effect');
        }
        if ($this->proxymaDispatcher !== null) {
            $dispatchResult = ($this->proxymaDispatcher)($intentOperationId, $intentAct->id, $xml);
            $edoPackageId = $dispatchResult['edo_package_id'];
            $signedXmlFileId = $dispatchResult['signed_xml_file_id'];
        } else {
            $edoPackageId = 'edo-691-'.$intentOperationId;
            $signedXmlFileId = $intentAct->signedXmlFileId;
        }

        // S05 Tx2: Reconcile and persist final edo_package_id / signed_xml_file_id.
        $persistFn = function () use ($ctx, $companyId, $intentAct, $edoPackageId, $signedXmlFileId, $now): \FlexCrm\Verticals\Construction\Domain\Entities\Ks2Act {
            $locked = $this->ks2Acts->findById($ctx->accountId->value, $companyId, $intentAct->id, forUpdate: true) ?? $intentAct;
            $updated = $locked->markEdoDispatched($edoPackageId, $signedXmlFileId, $now);
            $this->ks2Acts->save($updated);

            return $updated;
        };

        /** @var \FlexCrm\Verticals\Construction\Domain\Entities\Ks2Act $savedAct */
        $savedAct = $this->txRunner !== null
            ? ($this->txRunner)($persistFn)
            : $persistFn();

        return new DispatchKs2Edo691Output(
            ks2ActId: $savedAct->id,
            status: $savedAct->status->value,
            edoPackageId: $edoPackageId,
            signedXmlFileId: $savedAct->signedXmlFileId,
            xmlSha256: $xmlSha256,
        );
    }
}
