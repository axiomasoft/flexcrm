<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Application\Services;

use Closure;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\Access\Contracts\ResolvedFieldPolicy;
use FlexCrm\Modules\Access\Domain\Contracts\EpochFenceRepository;
use FlexCrm\Modules\Access\Domain\ValueObjects\AuthzContextToken;
use InvalidArgumentException;
use LogicException;

/**
 * Contour 4: Cursor-paged export executor with per-page PG 19 Epoch Fence verification (`ADR-N19`, `S04`, `S08`, `S11`).
 *
 * Reads datasets in pages of up to `500` rows (`DEFAULT_PAGE_SIZE = 500`). Before reading EACH page:
 * 1. Opens a short read-only `Tx1` via the injected transaction runner (setting `SET LOCAL flexcrm.*`).
 * 2. Calls `access.verify_epoch_fence_v1(...)` via `EpochFenceRepository`.
 * 3. On any mismatch (`matched === false`):
 *    - Rolls back the page `Tx1`,
 *    - Invokes the temp file cleanup callback (`unlink($tempFilePath)`) strictly outside `Tx1` (`S04`),
 *    - Records audit event `export.aborted_by_epoch_change` (`actor_id`, `export_id`, `aborted_at_page`),
 *    - Throws `DomainProblem(ProblemCategory::Conflict, 'access.epoch_fence_stale', ...)` (HTTP 409).
 * 4. Passes every exported row through `FieldPolicyEnforcer::sanitizeRecord(..., isExportContext: true)`
 *    before writing to the export sink outside `Tx1` (`S04`).
 *
 * @phpstan-import-type FlsFieldRule from FieldPolicyEnforcer
 * @phpstan-type ExportTxContext array{
 *     account_id: string,
 *     company_id: string,
 *     actor_id: string,
 *     active_role_id: string,
 *     visible_company_ids: list<string>,
 *     page_number: int
 * }
 * @phpstan-type ExportPagePayload array{
 *     rows: list<array<string, mixed>>,
 *     next_cursor: ?string
 * }
 */
final readonly class ExportEpochFencedCursor
{
    public const int DEFAULT_PAGE_SIZE = 500;

    public const string AUDIT_EVENT_ABORTED = 'export.aborted_by_epoch_change';

    /**
     * @param (Closure(ExportTxContext, Closure(): ExportPagePayload): ExportPagePayload)|null $readOnlyTxRunner
     * @param (Closure(string, array<string, mixed>): void)|null $auditRecorder
     */
    public function __construct(
        private FieldPolicyEnforcer $fieldPolicyEnforcer,
        private EpochFenceRepository $epochFenceRepository,
        private ?Closure $readOnlyTxRunner = null,
        private ?Closure $auditRecorder = null,
    ) {}

    /**
     * Streams cursor-paged export rows with mandatory per-page `access.verify_epoch_fence_v1` recheck.
     *
     * @param array<string, FlsFieldRule>|ResolvedFieldPolicy $flsPolicy
     * @param Closure(?string, int): ExportPagePayload $pageFetcher Runs inside the short read-only `Tx1` after epoch check passes.
     * @param Closure(list<array<array-key, mixed>>, int): void $pageSink Consumes sanitized rows strictly outside `Tx1` (`S04`).
     * @param Closure(): void $cleanupTempFile Unlinks the temporary export file upon epoch abort (strictly outside `Tx1`).
     * @param (Closure(string, array<string, mixed>): void)|null $auditRecorder Optional per-call audit event sink.
     * @param (Closure(ExportTxContext, Closure(): ExportPagePayload): ExportPagePayload)|null $txRunner Optional per-call short read-only `Tx1` runner.
     * @return array{
     *     export_id: string,
     *     entity_type: string,
     *     pages_processed: int,
     *     rows_exported: int
     * }
     */
    #[\NoDiscard]
    public function export(
        AuthzContextToken $authz,
        string $exportId,
        string $entityType,
        array|ResolvedFieldPolicy $flsPolicy,
        Closure $pageFetcher,
        Closure $pageSink,
        Closure $cleanupTempFile,
        int $pageSize = self::DEFAULT_PAGE_SIZE,
        ?string $sessionId = null,
        ?Closure $auditRecorder = null,
        ?Closure $txRunner = null,
    ): array {
        if (trim($exportId) === '') {
            throw new InvalidArgumentException('Export ID must not be empty.');
        }

        if (trim($entityType) === '') {
            throw new InvalidArgumentException('Export entity type must not be empty.');
        }

        if ($pageSize < 1 || $pageSize > self::DEFAULT_PAGE_SIZE) {
            throw new InvalidArgumentException(sprintf(
                'Export page size must be between 1 and %d, got %d.',
                self::DEFAULT_PAGE_SIZE,
                $pageSize,
            ));
        }

        $runner = $txRunner ?? $this->readOnlyTxRunner;
        if ($runner === null) {
            throw new LogicException('ExportEpochFencedCursor requires a read-only Tx1 runner (fail closed).');
        }

        $audit = $auditRecorder ?? $this->auditRecorder;
        $cursor = null;
        $pageNumber = 0;
        $pagesProcessed = 0;
        $rowsExported = 0;

        while (true) {
            $pageNumber++;
            $txContext = [
                'account_id' => $authz->accountId,
                'company_id' => $authz->companyId,
                'actor_id' => $authz->actorId,
                'active_role_id' => $authz->activeRoleId,
                'visible_company_ids' => $authz->visibleCompanyIds,
                'page_number' => $pageNumber,
            ];

            try {
                $page = $runner(
                    $txContext,
                    function () use ($authz, $sessionId, $pageFetcher, $cursor, $pageSize, $pageNumber): array {
                        $this->assertCurrent($authz, $sessionId, $pageNumber);
                        $page = $pageFetcher($cursor, $pageSize);
                        $this->assertCurrent($authz, $sessionId, $pageNumber);
                        if (count($page['rows']) > $pageSize) {
                            throw new LogicException('Export fetch exceeded its page size.');
                        }

                        return $page;
                    },
                );
                $rawRows = $page['rows'];
                $nextCursor = $page['next_cursor'];

                if ($rawRows === []) {
                    break;
                }

                $sanitizedRows = [];
                foreach ($rawRows as $row) {
                    $sanitizedRows[] = $this->fieldPolicyEnforcer->sanitizeRecord(
                        entityType: $entityType,
                        record: $row,
                        policy: $flsPolicy,
                        isExportContext: true,
                    );
                }

                // Strictly outside Tx1 (S04): stream sanitized rows to temporary export file/buffer.
                $pageSink($sanitizedRows, $pageNumber);
                $pagesProcessed++;
                $rowsExported += count($sanitizedRows);

                if ($nextCursor === null || $nextCursor === '') {
                    // The last sink may have taken arbitrarily long. Fence publication separately.
                    $runner($txContext, function () use ($authz, $sessionId, $pageNumber): array {
                        $this->assertCurrent($authz, $sessionId, $pageNumber);

                        return ['rows' => [], 'next_cursor' => null];
                    });
                }
            } catch (DomainProblem|WireError $problem) {
                // The authorization pipeline can reject a withdrawn assignment before Tx1 calls its reader.
                if ($problem instanceof WireError && in_array($problem->errorCode, ['role_inactive', 'authorization_stale_revoked'], true)) {
                    $problem = new DomainProblem(
                        category: ProblemCategory::Conflict,
                        errorCode: 'access.epoch_fence_stale',
                        detail: 'The prepared export authorization is no longer current.',
                        context: ['aborted_at_page' => $pageNumber, 'stale_dimension' => 'assignment'],
                        retryable: true,
                    );
                }
                if ($problem instanceof DomainProblem && $problem->errorCode === 'access.epoch_fence_stale') {
                    // Strictly outside Tx1 (S04): unlink temp export file and record audit event.
                    $cleanupTempFile();

                    if ($audit !== null) {
                        $staleDim = is_string($problem->context['stale_dimension'] ?? null)
                            ? $problem->context['stale_dimension']
                            : 'epoch_mismatch';
                        $actualEpochs = is_int($problem->context['actual_rev'] ?? null)
                            && is_int($problem->context['actual_policy'] ?? null)
                            && is_int($problem->context['actual_role'] ?? null)
                            && is_int($problem->context['actual_app_seat'] ?? null)
                            ? [
                                'rev_epoch' => $problem->context['actual_rev'],
                                'policy_epoch' => $problem->context['actual_policy'],
                                'role_epoch' => $problem->context['actual_role'],
                                'app_seat_epoch' => $problem->context['actual_app_seat'],
                            ]
                            : null;

                        $audit(self::AUDIT_EVENT_ABORTED, [
                            'event' => self::AUDIT_EVENT_ABORTED,
                            'actor_id' => $authz->actorId,
                            'account_id' => $authz->accountId,
                            'company_id' => $authz->companyId,
                            'active_role_id' => $authz->activeRoleId,
                            'export_id' => $exportId,
                            'entity_type' => $entityType,
                            'aborted_at_page' => $pageNumber,
                            'stale_dimension' => $staleDim,
                            'expected_epochs' => $authz->epochs->toArray(),
                            'actual_epochs' => $actualEpochs,
                        ]);
                    }
                }

                throw $problem;
            }

            if ($nextCursor === null || $nextCursor === '') {
                break;
            }

            $cursor = $nextCursor;
        }

        return [
            'export_id' => $exportId,
            'entity_type' => $entityType,
            'pages_processed' => $pagesProcessed,
            'rows_exported' => $rowsExported,
        ];
    }

    private function assertCurrent(AuthzContextToken $authz, ?string $sessionId, int $pageNumber): void
    {
        $verification = $this->epochFenceRepository->verifyEpochFence(
            accountId: $authz->accountId,
            companyId: $authz->companyId,
            actorId: $authz->actorId,
            activeRoleId: $authz->activeRoleId,
            revEpoch: $authz->epochs->revEpoch,
            policyEpoch: $authz->epochs->policyEpoch,
            roleEpoch: $authz->epochs->roleEpoch,
            appSeatEpoch: $authz->epochs->appSeatEpoch,
            sessionId: $sessionId,
        );

        if (($verification['matched'] ?? false) !== true || $authz->expiresAt <= time()) {
            $staleDimension = $authz->expiresAt <= time() ? 'expired' : ($verification['stale_dimension'] ?? 'epoch_mismatch');

            throw new DomainProblem(
                category: ProblemCategory::Conflict,
                errorCode: 'access.epoch_fence_stale',
                detail: sprintf(
                    'Export aborted on page %d because authorization epoch changed (%s).',
                    $pageNumber,
                    $staleDimension,
                ),
                context: [
                    'aborted_at_page' => $pageNumber,
                    'stale_dimension' => $staleDimension,
                    'actual_rev' => $verification['actual_rev'] ?? null,
                    'actual_policy' => $verification['actual_policy'] ?? null,
                    'actual_role' => $verification['actual_role'] ?? null,
                    'actual_app_seat' => $verification['actual_app_seat'] ?? null,
                ],
                retryable: true,
            );
        }
    }
}
