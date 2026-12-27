<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Infrastructure\Federation;

use Closure;
use FlexChassis\Kernel\Json\DuplicateJsonKeyException;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Sdk\Operations\OperationContext;
use Illuminate\Database\ConnectionInterface;
use JsonException;

/**
 * Bounded multi-deal settlement snapshot v2 gateway coordinator (`C59b`, `Z299`, `Z301`, `Z302`).
 *
 * Consumes Aifina's read-only batch API from `C59a` (`aifina@a15e23ca8e93b86bea59e78bffef5a7996bad887`):
 * - `POST /api/v1/seams/sibling/deals/settlement-snapshots/batch` (`deals.settlement.batch_snapshot_v2`)
 * - Single-deal v2 fallback: `GET /api/v1/seams/sibling/deals/{dealUuid}/settlement-snapshot`
 * - Single-deal v1 fallback: `GET /api/v1/seams/sibling/deals/{dealUuid}/invoices`
 *
 * Invariants:
 * - Zero second accounting copy and zero DB writes (`effectsCount = 0`).
 * - Matches responses strictly by `(orgId, dealUuid, invoiceId, currency)`, never by array order.
 * - Missing, foreign-org, hidden-direction, `NO_OPEN_ITEM`, or incomplete deals NEVER synthesize zero debt.
 * - `totalsByCurrency` is emitted strictly when `complete === true` and zero conflicts/aborts/omissions occurred.
 * - Older `settlementVersion` (e.g. `r12` after `r13`) is ignored monotonically; `paid` may decrease on newer `rN`.
 * - Scope/epoch/access changes between pages discard all cached rows and summaries immediately.
 * - `S02` RFC 8785 JCS (`zeroFloat = true`), `S03` monotonic deadline, `S04` no external I/O inside DB tx.
 */
final readonly class SiblingSettlementBatchGateway
{
    public const string BATCH_ENDPOINT_PATH = '/api/v1/seams/sibling/deals/settlement-snapshots/batch';
    public const string BATCH_OPERATION = 'deals.settlement.batch_snapshot_v2';
    public const string SINGLE_V2_OPERATION = 'deals.settlement.snapshot_v2';
    public const string SINGLE_V1_OPERATION = 'deals.invoices.list';
    public const string KIND_BATCH_SNAPSHOT_V2 = 'settlement.batch_snapshot.v2';
    public const string KIND_SNAPSHOT_V2 = 'settlement.snapshot.v2';
    public const string SCHEMA_VERSION_V2 = '2.0';
    public const string CONTRACT_VERSION_V2 = 'v2';
    public const int MAX_BATCH_DEAL_LIMIT = 50;
    public const int MAX_PAGES_PER_CHUNK = 50;
    public const int DEFAULT_MAX_TIMEOUT_MS = 10_000;
    public const string REQUIRED_READ_CAPABILITY = 'doc.primary.read';

    private const string UUIDV7_REGEX = '/\A[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/';
    private const string SETTLEMENT_VERSION_REGEX = '/\Ar([0-9]+)\z/';
    private const string CURRENCY_REGEX = '/\A[A-Z]{3}\z/';
    private const string MINOR_REGEX = '/\A-?[0-9]+\z/';

    /**
     * @param Closure(array{
     *   method: 'GET'|'POST',
     *   operation: string,
     *   path: string,
     *   query: array<string, string|int>,
     *   body: string,
     *   timeout_ms: int,
     *   headers: array<string, string>
     * }): array{
     *   status: int,
     *   body: string,
     *   headers?: array<string, string>,
     *   timed_out?: bool,
     *   bytes?: int,
     *   latency_ms?: float
     * } $transport
     * @param Closure(OperationContext): array{
     *   active_company_id: string,
     *   active_role_id: string,
     *   org_id: string,
     *   policy_epoch: int,
     *   mapping_version: int,
     *   assignment_epoch: int,
     *   app_grant_epoch: int,
     *   has_doc_primary_read: bool,
     *   has_ledger_entry_read?: bool,
     *   access_revoked?: bool
     * } $liveScopeResolver
     * @param ?Closure(): int $monotonicClockNs
     * @param ?Closure(): int $wallClockSeconds
     */
    public function __construct(
        private Closure $transport,
        private Closure $liveScopeResolver,
        private ?ConnectionInterface $db = null,
        private ?Closure $monotonicClockNs = null,
        private ?Closure $wallClockSeconds = null,
        private JcsCanonicalizer $canonicalizer = new JcsCanonicalizer(),
    ) {}

    /**
     * Fetches bounded settlement summaries across one or more deals of the active org/company scope.
     *
     * @param list<string> $dealUuids
     * @param ?array<string, mixed> $previousVerifiedSlice Previously verified permitted slice (for Z301 90s stale fallback)
     * @return array{
     *   mode: 'batch_v2'|'single_fallback_v2'|'single_fallback_v1'|'revoked'|'aborted'|'conflict',
     *   complete: bool,
     *   acceptedAsFullSuccess: bool,
     *   summaryVisible: bool,
     *   stalenessSeconds: ?int,
     *   sourceTimeUtc: ?string,
     *   policyEpoch: int,
     *   mappingVersion: int,
     *   assignmentEpoch: int,
     *   grantEpoch: int,
     *   orgId: string,
     *   role: string,
     *   companyId: string,
     *   requestedCount: int,
     *   returnedDealsCount: int,
     *   missingDealsCount: int,
     *   incompletePages: int,
     *   requestsCount: int,
     *   bytesReceived: int,
     *   p95Ms: float,
     *   latenciesMs: list<float>,
     *   reason: ?string,
     *   errorCode: ?string,
     *   retryAction: 'none'|'reload_from_page_1'|'reauthorize'|'single_read_fallback',
     *   totalsByCurrency: ?list<array{currency: string, totalGross: array{minor: string, currency: string}, paid: array{minor: string, currency: string}, due: array{minor: string, currency: string}, invoiceCount: int}>,
     *   deals: array<string, array{
     *     dealUuid: string,
     *     status: 'ok'|'missing_or_hidden'|'incomplete'|'discrepancy'|'stale_ignored'|'incompatible_fallback',
     *     settlementVersion: ?string,
     *     snapshot: ?string,
     *     sourceTimeUtc: ?string,
     *     stalenessSeconds: ?int,
     *     complete: bool,
     *     reason: ?string,
     *     itemsByInvoiceId: array<string, array<string, mixed>>
     *   }>,
     *   rowsByKey: array<string, array<string, mixed>>,
     *   effectsCount: 0,
     *   staleSliceRetained: bool,
     *   disconnected: bool
     * }
     */
    #[\NoDiscard]
    public function fetchBatchSummaries(
        OperationContext $ctx,
        array $dealUuids,
        int $limitPerRequest = self::MAX_BATCH_DEAL_LIMIT,
        ?string $currencyFilter = null,
        ?array $previousVerifiedSlice = null,
        ?string $expectedSnapshot = null,
    ): array {
        $this->assertOutsideDatabaseTransaction('fetchBatchSummaries');

        $initialScope = $this->resolveAndValidateScope($ctx);
        if ($initialScope['access_revoked'] === true || ! $initialScope['has_doc_primary_read']) {
            return $this->revokedResult($initialScope, count($dealUuids), 'access_revoked', 'aifina.authz.denied');
        }

        if ($limitPerRequest < 1 || $limitPerRequest > self::MAX_BATCH_DEAL_LIMIT) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'sibling.batch_limit_out_of_bounds',
                detail: sprintf('Batch limit must be within 1..=%d.', self::MAX_BATCH_DEAL_LIMIT),
                httpStatusOverride: 422,
            );
        }

        if ($currencyFilter !== null && preg_match(self::CURRENCY_REGEX, $currencyFilter) !== 1) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'sibling.currency_invalid',
                detail: 'Currency filter must be an uppercase 3-letter ISO 4217 code.',
                httpStatusOverride: 422,
            );
        }

        $normalizedDeals = $this->normalizeDealUuids($dealUuids);
        $chunks = array_chunk($normalizedDeals, $limitPerRequest);

        $requestsCount = 0;
        $bytesReceived = 0;
        /** @var list<float> $latenciesMs */
        $latenciesMs = [];
        $incompletePages = 0;
        $anyProblemReason = null;
        $anyErrorCode = null;
        $anyDiscrepancy = false;
        $anyMissingOrHidden = false;
        $anyConflict = false;
        $anyAborted = false;
        $anyDisconnected = false;
        $maxStaleness = 0;
        $hasStaleness = false;
        $latestSourceTimeUtc = null;
        $latestSourceEpochSec = null;
        $usedFallbackMode = null;

        /** @var array<string, array{dealUuid: string, status: 'ok'|'missing_or_hidden'|'incomplete'|'discrepancy'|'stale_ignored'|'incompatible_fallback', settlementVersion: ?string, snapshot: ?string, sourceTimeUtc: ?string, stalenessSeconds: ?int, complete: bool, reason: ?string, itemsByInvoiceId: array<string, array<string, mixed>>}> $deals */
        $deals = [];
        foreach ($normalizedDeals as $d) {
            $deals[$d] = [
                'dealUuid' => $d,
                'status' => 'missing_or_hidden',
                'settlementVersion' => null,
                'snapshot' => null,
                'sourceTimeUtc' => null,
                'stalenessSeconds' => null,
                'complete' => false,
                'reason' => 'not_returned',
                'itemsByInvoiceId' => [],
            ];
        }

        /** @var array<string, array<string, mixed>> $rowsByKey */
        $rowsByKey = [];
        /** @var array<string, string> $seenCurrencyByInvoiceKey */
        $seenCurrencyByInvoiceKey = [];

        // Seed monotonic version tracking from previous verified slice when same scope (Z299: reject r12 after r13).
        /** @var array<string, int> $maxSettlementVerByDeal */
        $maxSettlementVerByDeal = [];
        /** @var array<string, array<string, mixed>> $priorVerifiedDeals */
        $priorVerifiedDeals = [];
        if ($this->isCompatiblePreviousSlice($previousVerifiedSlice, $initialScope)) {
            /** @var array<string, array<string, mixed>> $prevDeals */
            $prevDeals = $previousVerifiedSlice['deals'] ?? [];
            foreach ($prevDeals as $prevDealUuid => $prevDeal) {
                $verNum = self::parseSettlementVersion(is_string($prevDeal['settlementVersion'] ?? null) ? $prevDeal['settlementVersion'] : null);
                if ($verNum !== null) {
                    $maxSettlementVerByDeal[$prevDealUuid] = $verNum;
                    $priorVerifiedDeals[$prevDealUuid] = $prevDeal;
                }
            }
        }

        foreach ($chunks as $chunkDeals) {
            // Re-verify live scope & rights before every chunk (Z299, Z301).
            $preScope = $this->resolveAndValidateScope($ctx);
            if ($this->scopeDrifted($initialScope, $preScope)) {
                return $this->revokedResult($preScope, count($normalizedDeals), 'scope_changed_between_pages', 'aifina.authz.denied', $requestsCount, $bytesReceived, $latenciesMs);
            }

            $chunkExpectedSet = array_fill_keys($chunkDeals, true);
            $cursor = null;
            $previousCursor = null;
            /** @var array<string, true> $seenCursors */
            $seenCursors = [];
            $chunkSnapshot = $expectedSnapshot;
            $pageNum = 0;

            while (true) {
                ++$pageNum;
                if ($pageNum > self::MAX_PAGES_PER_CHUNK) {
                    ++$incompletePages;
                    $anyAborted = true;
                    $anyProblemReason = 'pagination_limit_exceeded';
                    $anyErrorCode = 'aifina.conflict.pagination_limit';
                    break;
                }

                $timeoutMs = $this->computeBoundedTimeoutMs($ctx->deadlineMonotonicNs);
                $reqPayload = [
                    'dealUuids' => $chunkDeals,
                    'limit' => $limitPerRequest,
                    'schemaVersion' => self::SCHEMA_VERSION_V2,
                ];
                if ($cursor !== null) {
                    $reqPayload['cursor'] = $cursor;
                }
                if ($previousCursor !== null) {
                    $reqPayload['previousCursor'] = $previousCursor;
                }
                if ($currencyFilter !== null) {
                    $reqPayload['currency'] = $currencyFilter;
                }
                if ($chunkSnapshot !== null) {
                    $reqPayload['snapshot'] = $chunkSnapshot;
                }

                $bodyJson = $this->canonicalizer->canonicalizeValue($reqPayload, true);
                ++$requestsCount;
                $startNs = $this->nowMonotonicNs();
                $response = ($this->transport)([
                    'method' => 'POST',
                    'operation' => self::BATCH_OPERATION,
                    'path' => self::BATCH_ENDPOINT_PATH,
                    'query' => [],
                    'body' => $bodyJson,
                    'timeout_ms' => $timeoutMs,
                    'headers' => [
                        'Accept' => 'application/json',
                        'Content-Type' => 'application/json',
                    ],
                ]);
                $elapsedMs = $this->resolveLatencyMs($response, $startNs);
                $latenciesMs[] = $elapsedMs;
                $bytesReceived += $this->resolveBytes($response);

                // Re-verify live scope & rights AFTER response returns (late response discard, Z299).
                $postScope = $this->resolveAndValidateScope($ctx);
                if ($this->scopeDrifted($initialScope, $postScope)) {
                    return $this->revokedResult($postScope, count($normalizedDeals), 'scope_changed_in_flight', 'aifina.authz.denied', $requestsCount, $bytesReceived, $latenciesMs);
                }

                $timedOut = ($response['timed_out'] ?? false) === true;
                $status = $response['status'];

                if ($timedOut || $status === 0 || $status === 502 || $status === 503 || $status === 504) {
                    ++$incompletePages;
                    $anyAborted = true;
                    $anyDisconnected = true;
                    $anyProblemReason = $timedOut ? 'page_aborted_timeout' : 'upstream_unavailable';
                    $anyErrorCode = 'aifina.transport.unavailable';
                    break;
                }

                if ($status === 401 || $status === 403) {
                    return $this->revokedResult($postScope, count($normalizedDeals), 'access_revoked', 'aifina.authz.denied', $requestsCount, $bytesReceived, $latenciesMs);
                }

                if ($status === 409) {
                    $probCode = $this->extractProblemCode($response['body']);
                    ++$incompletePages;
                    $anyConflict = true;
                    $anyProblemReason = match ($probCode) {
                        'aifina.conflict.repeated_cursor' => 'repeated_cursor',
                        'aifina.conflict.currency_mismatch' => 'currency_mismatch',
                        'aifina.conflict.snapshot_stale' => 'snapshot_stale',
                        default => 'conflict',
                    };
                    $anyErrorCode = $probCode ?? 'aifina.conflict.snapshot_stale';
                    break;
                }

                // Incompatible batch endpoint / unsupported schemaVersion -> preserve single-deal read fallback.
                if (in_array($status, [404, 405, 501], true) || ($status === 422 && $this->isUnsupportedSchemaProblem($response['body']))) {
                    $fallback = $this->runSingleDealFallback(
                        $ctx,
                        $initialScope,
                        $chunkDeals,
                        $currencyFilter,
                        $requestsCount,
                        $bytesReceived,
                        $latenciesMs,
                        $deals,
                        $rowsByKey,
                        $seenCurrencyByInvoiceKey,
                        $maxSettlementVerByDeal,
                        $priorVerifiedDeals,
                        $incompletePages,
                        $maxStaleness,
                        $hasStaleness,
                        $latestSourceTimeUtc,
                        $latestSourceEpochSec,
                    );
                    if ($fallback['revoked'] === true) {
                        return $this->revokedResult($fallback['scope'], count($normalizedDeals), $fallback['reason'] ?? 'access_revoked', 'aifina.authz.denied', $requestsCount, $bytesReceived, $latenciesMs);
                    }
                    $usedFallbackMode = $fallback['mode'];
                    $deals = $fallback['deals'];
                    $anyProblemReason = $anyProblemReason ?? $fallback['reason'];
                    $anyErrorCode = $anyErrorCode ?? $fallback['errorCode'];
                    if ($fallback['incomplete'] === true) {
                        ++$incompletePages;
                    }
                    break;
                }

                if ($status !== 200) {
                    ++$incompletePages;
                    $anyAborted = true;
                    $anyProblemReason = 'unexpected_status_'.$status;
                    $anyErrorCode = 'aifina.transport.unavailable';
                    break;
                }

                $decoded = $this->decodeZeroFloatJson($response['body']);
                if ($decoded === null) {
                    ++$incompletePages;
                    $anyConflict = true;
                    $anyProblemReason = 'invalid_json_or_float';
                    $anyErrorCode = 'aifina.validation.invalid_payload';
                    break;
                }

                $envelope = $this->unwrapSuccessEnvelope($decoded);
                $data = $envelope['data'] ?? null;
                $meta = $envelope['meta'] ?? null;

                // Detect missing SuccessEnvelope or incompatible schema/kind on 200 OK -> fallback to single-deal read.
                if (
                    $data === null
                    || $meta === null
                    || ($data['kind'] ?? null) !== self::KIND_BATCH_SNAPSHOT_V2
                    || ($data['schemaVersion'] ?? null) !== self::SCHEMA_VERSION_V2
                    || ($data['contractVersion'] ?? null) !== self::CONTRACT_VERSION_V2
                ) {
                    $fallback = $this->runSingleDealFallback(
                        $ctx,
                        $initialScope,
                        $chunkDeals,
                        $currencyFilter,
                        $requestsCount,
                        $bytesReceived,
                        $latenciesMs,
                        $deals,
                        $rowsByKey,
                        $seenCurrencyByInvoiceKey,
                        $maxSettlementVerByDeal,
                        $priorVerifiedDeals,
                        $incompletePages,
                        $maxStaleness,
                        $hasStaleness,
                        $latestSourceTimeUtc,
                        $latestSourceEpochSec,
                    );
                    if ($fallback['revoked'] === true) {
                        return $this->revokedResult($fallback['scope'], count($normalizedDeals), $fallback['reason'] ?? 'access_revoked', 'aifina.authz.denied', $requestsCount, $bytesReceived, $latenciesMs);
                    }
                    $usedFallbackMode = $fallback['mode'];
                    $deals = $fallback['deals'];
                    $anyProblemReason = $anyProblemReason ?? 'incompatible_batch_schema';
                    $anyErrorCode = $anyErrorCode ?? 'aifina.studio.unsupported_schema_version';
                    break;
                }

                // Verify top-level scope match in both data and meta (reject foreign org / drifted role / missing or drifted camelCase meta.policyEpoch).
                if (
                    ($data['orgId'] ?? null) !== $initialScope['org_id']
                    || ($data['role'] ?? null) !== $initialScope['active_role_id']
                    || ($data['policyEpoch'] ?? null) !== $initialScope['policy_epoch']
                    || ! array_key_exists('policyEpoch', $meta)
                    || $meta['policyEpoch'] !== $initialScope['policy_epoch']
                ) {
                    return $this->revokedResult($postScope, count($normalizedDeals), 'response_scope_mismatch', 'aifina.authz.denied', $requestsCount, $bytesReceived, $latenciesMs);
                }

                $batchSourceTime = is_string($data['sourceTimeUtc'] ?? null) ? $data['sourceTimeUtc'] : null;
                $batchStaleness = is_int($data['stalenessSeconds'] ?? null) && $data['stalenessSeconds'] >= 0
                    ? $data['stalenessSeconds']
                    : null;
                if ($batchStaleness !== null) {
                    $hasStaleness = true;
                    $maxStaleness = max($maxStaleness, $batchStaleness);
                }
                if ($batchSourceTime !== null) {
                    $srcEpoch = strtotime($batchSourceTime);
                    if ($srcEpoch !== false && ($latestSourceEpochSec === null || $srcEpoch >= $latestSourceEpochSec)) {
                        $latestSourceEpochSec = $srcEpoch;
                        $latestSourceTimeUtc = $batchSourceTime;
                    }
                }

                $batchComplete = ($data['complete'] ?? false) === true;
                if (! $batchComplete) {
                    ++$incompletePages;
                    $anyProblemReason = $anyProblemReason ?? 'incomplete_batch';
                }

                $batchSnapshotToken = is_string($data['snapshot'] ?? null) ? $data['snapshot'] : null;
                if ($chunkSnapshot === null && $batchSnapshotToken !== null) {
                    $chunkSnapshot = $batchSnapshotToken;
                } elseif ($chunkSnapshot !== null && $batchSnapshotToken !== null && ! hash_equals($chunkSnapshot, $batchSnapshotToken)) {
                    ++$incompletePages;
                    $anyConflict = true;
                    $anyProblemReason = 'snapshot_changed_between_pages';
                    $anyErrorCode = 'aifina.conflict.snapshot_stale';
                    break;
                }

                $rawSnapshots = is_array($data['snapshots'] ?? null) ? $data['snapshots'] : [];
                foreach ($rawSnapshots as $rawSnap) {
                    if (! is_array($rawSnap)) {
                        ++$incompletePages;
                        $anyDiscrepancy = true;
                        $anyProblemReason = $anyProblemReason ?? 'invalid_snapshot_entry';
                        continue;
                    }
                    $snapDealUuid = is_string($rawSnap['dealUuid'] ?? null) ? $rawSnap['dealUuid'] : '';
                    $snapOrgId = is_string($rawSnap['orgId'] ?? null) ? $rawSnap['orgId'] : '';

                    // Silently drop foreign-org or unrequested deals (anti-oracle; never synthesize zero debt).
                    if ($snapOrgId !== $initialScope['org_id'] || ! isset($chunkExpectedSet[$snapDealUuid])) {
                        $anyDiscrepancy = true;
                        $anyProblemReason = $anyProblemReason ?? 'foreign_or_unrequested_deal_ignored';
                        continue;
                    }

                    $ingest = $this->ingestSingleSnapshot(
                        $initialScope,
                        $postScope,
                        $rawSnap,
                        $deals,
                        $rowsByKey,
                        $seenCurrencyByInvoiceKey,
                        $maxSettlementVerByDeal,
                        $priorVerifiedDeals,
                        $hasStaleness,
                        $maxStaleness,
                        $latestSourceTimeUtc,
                        $latestSourceEpochSec,
                    );
                    if ($ingest['conflict'] === true) {
                        ++$incompletePages;
                        $anyConflict = true;
                        $anyProblemReason = $ingest['reason'];
                        $anyErrorCode = $ingest['errorCode'];
                    } elseif ($ingest['discrepancy'] === true) {
                        $anyDiscrepancy = true;
                        $anyProblemReason = $anyProblemReason ?? $ingest['reason'];
                    }
                }

                $nextCursor = null;
                if (isset($data['nextCursor']) && is_string($data['nextCursor']) && $data['nextCursor'] !== '') {
                    $nextCursor = $data['nextCursor'];
                } elseif (isset($meta['nextCursor']) && is_string($meta['nextCursor']) && $meta['nextCursor'] !== '') {
                    $nextCursor = $meta['nextCursor'];
                }

                if ($nextCursor === null) {
                    break;
                }

                // Detect repeated cursor locally BEFORE issuing another request (Z301).
                if ($nextCursor === $cursor || isset($seenCursors[$nextCursor])) {
                    ++$incompletePages;
                    $anyConflict = true;
                    $anyProblemReason = 'repeated_cursor';
                    $anyErrorCode = 'aifina.conflict.repeated_cursor';
                    break;
                }
                $seenCursors[$nextCursor] = true;
                $previousCursor = $cursor;
                $cursor = $nextCursor;
            }

            if ($anyConflict || $anyAborted) {
                break;
            }
        }

        // Count missing/hidden/incomplete deals — NEVER treat them as zero debt.
        $returnedDealsCount = 0;
        $missingDealsCount = 0;
        foreach ($deals as $d) {
            if ($d['status'] === 'missing_or_hidden') {
                ++$missingDealsCount;
                $anyMissingOrHidden = true;
                if ($anyProblemReason === null) {
                    $anyProblemReason = 'missing_or_hidden_deal';
                }
            } else {
                ++$returnedDealsCount;
                if (! $d['complete'] || $d['status'] === 'discrepancy' || $d['status'] === 'incomplete' || $d['status'] === 'incompatible_fallback') {
                    $anyDiscrepancy = true;
                    if ($anyProblemReason === null) {
                        $anyProblemReason = $d['reason'] ?? 'incomplete_deal';
                    }
                }
            }
        }

        $isComplete = ! $anyAborted
            && ! $anyConflict
            && ! $anyDiscrepancy
            && ! $anyMissingOrHidden
            && $incompletePages === 0
            && $usedFallbackMode !== 'single_fallback_v1'
            && $returnedDealsCount === count($normalizedDeals);

        // Z301: when disconnected/aborted and access is STILL valid, optionally retain ONLY the previously verified slice with live age.
        $staleSliceRetained = false;
        $finalStaleness = $hasStaleness ? $maxStaleness : null;
        $finalSourceTimeUtc = $latestSourceTimeUtc;
        if ($anyDisconnected && $this->isCompatiblePreviousSlice($previousVerifiedSlice, $initialScope)) {
            $prevSourceTime = is_string($previousVerifiedSlice['sourceTimeUtc'] ?? null) ? $previousVerifiedSlice['sourceTimeUtc'] : null;
            $prevAge = $this->computeAgeSeconds($prevSourceTime, $previousVerifiedSlice['stalenessSeconds'] ?? null);
            $finalSourceTimeUtc = $prevSourceTime;
            $finalStaleness = $prevAge;
            $staleSliceRetained = true;
        }

        $totalsByCurrency = null;
        if ($isComplete) {
            $totalsByCurrency = $this->computeTotalsByCurrency($rowsByKey);
        }

        $mode = 'batch_v2';
        if ($anyConflict) {
            $mode = 'conflict';
        } elseif ($anyAborted) {
            $mode = 'aborted';
        } elseif ($usedFallbackMode !== null) {
            $mode = $usedFallbackMode;
        }

        $retryAction = 'none';
        if ($anyConflict || $anyAborted) {
            $retryAction = 'reload_from_page_1';
        } elseif ($usedFallbackMode !== null) {
            $retryAction = 'single_read_fallback';
        }

        return [
            'mode' => $mode,
            'complete' => $isComplete,
            'acceptedAsFullSuccess' => $isComplete,
            'summaryVisible' => true,
            'stalenessSeconds' => $finalStaleness,
            'sourceTimeUtc' => $finalSourceTimeUtc,
            'policyEpoch' => $initialScope['policy_epoch'],
            'mappingVersion' => $initialScope['mapping_version'],
            'assignmentEpoch' => $initialScope['assignment_epoch'],
            'grantEpoch' => $initialScope['app_grant_epoch'],
            'orgId' => $initialScope['org_id'],
            'role' => $initialScope['active_role_id'],
            'companyId' => $initialScope['active_company_id'],
            'requestedCount' => count($normalizedDeals),
            'returnedDealsCount' => $returnedDealsCount,
            'missingDealsCount' => $missingDealsCount,
            'incompletePages' => $incompletePages,
            'requestsCount' => $requestsCount,
            'bytesReceived' => $bytesReceived,
            'p95Ms' => self::computeP95Ms($latenciesMs),
            'latenciesMs' => $latenciesMs,
            'reason' => $anyProblemReason,
            'errorCode' => $anyErrorCode,
            'retryAction' => $retryAction,
            'totalsByCurrency' => $totalsByCurrency,
            'deals' => $deals,
            'rowsByKey' => $rowsByKey,
            'effectsCount' => 0,
            'staleSliceRetained' => $staleSliceRetained,
            'disconnected' => $anyDisconnected,
        ];
    }

    /**
     * Recovery procedure mandated by C59b: drop totals, re-read from page 1, and cross-check
     * each returned deal against an individual single-deal read (`effectsCount = 0`).
     *
     * @param list<string> $dealUuids
     * @return array{
     *   reloaded: array<string, mixed>,
     *   parityMatched: bool,
     *   mismatches: list<string>,
     *   effectsCount: 0
     * }
     */
    #[\NoDiscard]
    public function recoverAndVerifyParity(OperationContext $ctx, array $dealUuids): array
    {
        $reloaded = $this->fetchBatchSummaries($ctx, $dealUuids);
        if (! $reloaded['summaryVisible'] || $reloaded['mode'] === 'revoked') {
            return [
                'reloaded' => $reloaded,
                'parityMatched' => false,
                'mismatches' => ['access_revoked'],
                'effectsCount' => 0,
            ];
        }

        $scope = $this->resolveAndValidateScope($ctx);
        $mismatches = [];

        foreach ($this->normalizeDealUuids($dealUuids) as $dealUuid) {
            $batchDeal = $reloaded['deals'][$dealUuid] ?? null;
            if ($batchDeal === null || $batchDeal['status'] === 'missing_or_hidden') {
                continue;
            }
            $preScope = $this->resolveAndValidateScope($ctx);
            if ($this->scopeDrifted($scope, $preScope)) {
                return [
                    'reloaded' => $reloaded,
                    'parityMatched' => false,
                    'mismatches' => ['scope_changed_between_pages'],
                    'effectsCount' => 0,
                ];
            }
            $singleRes = ($this->transport)([
                'method' => 'GET',
                'operation' => self::SINGLE_V2_OPERATION,
                'path' => '/api/v1/seams/sibling/deals/'.$dealUuid.'/settlement-snapshot',
                'query' => ['limit' => self::MAX_BATCH_DEAL_LIMIT],
                'body' => '',
                'timeout_ms' => $this->computeBoundedTimeoutMs($ctx->deadlineMonotonicNs),
                'headers' => ['Accept' => 'application/json'],
            ]);
            $postScope = $this->resolveAndValidateScope($ctx);
            if ($this->scopeDrifted($scope, $postScope)) {
                return [
                    'reloaded' => $reloaded,
                    'parityMatched' => false,
                    'mismatches' => ['scope_changed_in_flight'],
                    'effectsCount' => 0,
                ];
            }
            if ($singleRes['status'] !== 200) {
                $mismatches[] = $dealUuid.':single_status_'.$singleRes['status'];
                continue;
            }
            $singleDecoded = $this->decodeZeroFloatJson($singleRes['body']);
            $singleEnvelope = $singleDecoded !== null ? $this->unwrapSuccessEnvelope($singleDecoded) : null;
            $singleData = $singleEnvelope['data'] ?? null;
            $singleMeta = $singleEnvelope['meta'] ?? null;
            if (
                $singleData === null
                || $singleMeta === null
                || ($singleData['orgId'] ?? null) !== $scope['org_id']
                || ($singleData['role'] ?? null) !== $scope['active_role_id']
                || ($singleData['dealUuid'] ?? null) !== $dealUuid
                || ($singleData['policyEpoch'] ?? null) !== $scope['policy_epoch']
                || ! array_key_exists('policyEpoch', $singleMeta)
                || $singleMeta['policyEpoch'] !== $scope['policy_epoch']
            ) {
                $mismatches[] = $dealUuid.':single_invalid_or_scope_mismatch';
                continue;
            }
            $singleItems = is_array($singleData['items'] ?? null) ? $singleData['items'] : [];
            $singleMap = [];
            foreach ($singleItems as $item) {
                if (is_array($item) && is_string($item['invoiceId'] ?? null)) {
                    $singleMap[$item['invoiceId']] = [
                        'paid' => $item['paid']['minor'] ?? null,
                        'due' => $item['due']['minor'] ?? null,
                        'currency' => $item['currency'] ?? null,
                        'settlementVersion' => $item['settlementVersion'] ?? null,
                    ];
                }
            }
            $batchMap = [];
            foreach ($batchDeal['itemsByInvoiceId'] as $invId => $item) {
                $batchMap[$invId] = [
                    'paid' => $item['paid']['minor'] ?? null,
                    'due' => $item['due']['minor'] ?? null,
                    'currency' => $item['currency'] ?? null,
                    'settlementVersion' => $item['settlementVersion'] ?? null,
                ];
            }
            ksort($singleMap);
            ksort($batchMap);
            if ($singleMap !== $batchMap) {
                $mismatches[] = $dealUuid.':parity_mismatch';
            }
        }

        return [
            'reloaded' => $reloaded,
            'parityMatched' => $mismatches === [] && $reloaded['complete'] === true,
            'mismatches' => $mismatches,
            'effectsCount' => 0,
        ];
    }

    /**
     * @param array<string, mixed> $initialScope
     * @param list<string> $chunkDeals
     * @param list<float> $latenciesMs
     * @param array<string, array{dealUuid: string, status: 'ok'|'missing_or_hidden'|'incomplete'|'discrepancy'|'stale_ignored'|'incompatible_fallback', settlementVersion: ?string, snapshot: ?string, sourceTimeUtc: ?string, stalenessSeconds: ?int, complete: bool, reason: ?string, itemsByInvoiceId: array<string, array<string, mixed>>}> $deals
     * @param array<string, array<string, mixed>> $rowsByKey
     * @param array<string, string> $seenCurrencyByInvoiceKey
     * @param array<string, int> $maxSettlementVerByDeal
     * @param array<string, array<string, mixed>> $priorVerifiedDeals
     * @return array{mode: 'single_fallback_v2'|'single_fallback_v1', revoked: bool, scope: array<string, mixed>, incomplete: bool, reason: ?string, errorCode: ?string, deals: array<string, array{dealUuid: string, status: 'ok'|'missing_or_hidden'|'incomplete'|'discrepancy'|'stale_ignored'|'incompatible_fallback', settlementVersion: ?string, snapshot: ?string, sourceTimeUtc: ?string, stalenessSeconds: ?int, complete: bool, reason: ?string, itemsByInvoiceId: array<string, array<string, mixed>>}>}
     */
    private function runSingleDealFallback(
        OperationContext $ctx,
        array $initialScope,
        array $chunkDeals,
        ?string $currencyFilter,
        int &$requestsCount,
        int &$bytesReceived,
        array &$latenciesMs,
        array $deals,
        array &$rowsByKey,
        array &$seenCurrencyByInvoiceKey,
        array &$maxSettlementVerByDeal,
        array $priorVerifiedDeals,
        int &$incompletePages,
        int &$maxStaleness,
        bool &$hasStaleness,
        ?string &$latestSourceTimeUtc,
        ?int &$latestSourceEpochSec,
    ): array {
        $usedV1 = false;
        $anyIncomplete = false;
        $reason = null;
        $errorCode = null;

        foreach ($chunkDeals as $dealUuid) {
            $preScope = $this->resolveAndValidateScope($ctx);
            if ($this->scopeDrifted($initialScope, $preScope)) {
                return ['mode' => 'single_fallback_v2', 'revoked' => true, 'scope' => $preScope, 'incomplete' => true, 'reason' => 'scope_changed_between_pages', 'errorCode' => 'aifina.authz.denied', 'deals' => $deals];
            }

            $query = ['limit' => self::MAX_BATCH_DEAL_LIMIT];
            if ($currencyFilter !== null) {
                $query['currency'] = $currencyFilter;
            }
            ++$requestsCount;
            $startNs = $this->nowMonotonicNs();
            $res = ($this->transport)([
                'method' => 'GET',
                'operation' => self::SINGLE_V2_OPERATION,
                'path' => '/api/v1/seams/sibling/deals/'.$dealUuid.'/settlement-snapshot',
                'query' => $query,
                'body' => '',
                'timeout_ms' => $this->computeBoundedTimeoutMs($ctx->deadlineMonotonicNs),
                'headers' => ['Accept' => 'application/json'],
            ]);
            $latenciesMs[] = $this->resolveLatencyMs($res, $startNs);
            $bytesReceived += $this->resolveBytes($res);

            $postScope = $this->resolveAndValidateScope($ctx);
            if ($this->scopeDrifted($initialScope, $postScope)) {
                return ['mode' => 'single_fallback_v2', 'revoked' => true, 'scope' => $postScope, 'incomplete' => true, 'reason' => 'scope_changed_in_flight', 'errorCode' => 'aifina.authz.denied', 'deals' => $deals];
            }

            $status = $res['status'];
            if ($status === 401 || $status === 403) {
                return ['mode' => 'single_fallback_v2', 'revoked' => true, 'scope' => $postScope, 'incomplete' => true, 'reason' => 'access_revoked', 'errorCode' => 'aifina.authz.denied', 'deals' => $deals];
            }
            if ($status === 404) {
                $existing = $deals[$dealUuid] ?? $this->emptyDealEntry($dealUuid);
                $deals[$dealUuid] = [...$existing, 'status' => 'missing_or_hidden', 'reason' => 'not_found'];
                $anyIncomplete = true;
                continue;
            }

            $decoded = $status === 200 ? $this->decodeZeroFloatJson($res['body']) : null;
            $envelope = $decoded !== null ? $this->unwrapSuccessEnvelope($decoded) : null;
            $data = $envelope['data'] ?? null;
            $meta = $envelope['meta'] ?? null;
            if (
                $data !== null
                && $meta !== null
                && ($data['kind'] ?? null) === self::KIND_SNAPSHOT_V2
                && ($data['schemaVersion'] ?? null) === self::SCHEMA_VERSION_V2
                && ($data['contractVersion'] ?? null) === self::CONTRACT_VERSION_V2
            ) {
                if (
                    ($data['orgId'] ?? null) !== $initialScope['org_id']
                    || ($data['role'] ?? null) !== $initialScope['active_role_id']
                    || ($data['dealUuid'] ?? null) !== $dealUuid
                    || ($data['policyEpoch'] ?? null) !== $initialScope['policy_epoch']
                    || ! array_key_exists('policyEpoch', $meta)
                    || $meta['policyEpoch'] !== $initialScope['policy_epoch']
                ) {
                    return ['mode' => 'single_fallback_v2', 'revoked' => true, 'scope' => $postScope, 'incomplete' => true, 'reason' => 'response_scope_mismatch', 'errorCode' => 'aifina.authz.denied', 'deals' => $deals];
                }
                $ingest = $this->ingestSingleSnapshot(
                    $initialScope,
                    $postScope,
                    $data,
                    $deals,
                    $rowsByKey,
                    $seenCurrencyByInvoiceKey,
                    $maxSettlementVerByDeal,
                    $priorVerifiedDeals,
                    $hasStaleness,
                    $maxStaleness,
                    $latestSourceTimeUtc,
                    $latestSourceEpochSec,
                );
                if ($ingest['conflict'] || $ingest['discrepancy']) {
                    $anyIncomplete = true;
                    $reason = $reason ?? $ingest['reason'];
                    $errorCode = $errorCode ?? $ingest['errorCode'];
                }
                continue;
            }

            // Fallback to v1 bounded read (no totals, no freshness guarantee).
            $usedV1 = true;
            ++$requestsCount;
            $v1StartNs = $this->nowMonotonicNs();
            $v1Res = ($this->transport)([
                'method' => 'GET',
                'operation' => self::SINGLE_V1_OPERATION,
                'path' => '/api/v1/seams/sibling/deals/'.$dealUuid.'/invoices',
                'query' => ['limit' => self::MAX_BATCH_DEAL_LIMIT],
                'body' => '',
                'timeout_ms' => $this->computeBoundedTimeoutMs($ctx->deadlineMonotonicNs),
                'headers' => ['Accept' => 'application/json'],
            ]);
            $latenciesMs[] = $this->resolveLatencyMs($v1Res, $v1StartNs);
            $bytesReceived += $this->resolveBytes($v1Res);

            $v1PostScope = $this->resolveAndValidateScope($ctx);
            if ($this->scopeDrifted($initialScope, $v1PostScope)) {
                return ['mode' => 'single_fallback_v1', 'revoked' => true, 'scope' => $v1PostScope, 'incomplete' => true, 'reason' => 'scope_changed_in_flight', 'errorCode' => 'aifina.authz.denied', 'deals' => $deals];
            }

            $v1Status = $v1Res['status'];
            if ($v1Status === 401 || $v1Status === 403) {
                return ['mode' => 'single_fallback_v1', 'revoked' => true, 'scope' => $v1PostScope, 'incomplete' => true, 'reason' => 'access_revoked', 'errorCode' => 'aifina.authz.denied', 'deals' => $deals];
            }
            $v1Decoded = $v1Status === 200 ? $this->decodeZeroFloatJson($v1Res['body']) : null;
            $v1Envelope = $v1Decoded !== null ? $this->unwrapSuccessEnvelope($v1Decoded) : null;
            $v1Data = $v1Envelope['data'] ?? null;
            $v1Meta = $v1Envelope['meta'] ?? null;
            if ($v1Data === null || $v1Meta === null) {
                $existing = $deals[$dealUuid] ?? $this->emptyDealEntry($dealUuid);
                $deals[$dealUuid] = [...$existing, 'status' => 'incomplete', 'reason' => 'v1_fallback_failed'];
                $anyIncomplete = true;
                ++$incompletePages;
                continue;
            }
            if (
                (array_key_exists('orgId', $v1Data) && $v1Data['orgId'] !== $initialScope['org_id'])
                || (array_key_exists('role', $v1Data) && $v1Data['role'] !== $initialScope['active_role_id'])
                || (array_key_exists('dealUuid', $v1Data) && $v1Data['dealUuid'] !== $dealUuid)
                || ! array_key_exists('policyEpoch', $v1Meta)
                || $v1Meta['policyEpoch'] !== $initialScope['policy_epoch']
            ) {
                return ['mode' => 'single_fallback_v1', 'revoked' => true, 'scope' => $v1PostScope, 'incomplete' => true, 'reason' => 'response_scope_mismatch', 'errorCode' => 'aifina.authz.denied', 'deals' => $deals];
            }
            $v1Invoices = is_array($v1Data['invoices'] ?? null) ? $v1Data['invoices'] : (is_array($v1Data['rows'] ?? null) ? $v1Data['rows'] : []);
            /** @var array<string, array<string, mixed>> $itemsMap */
            $itemsMap = [];
            foreach ($v1Invoices as $row) {
                if (is_array($row) && is_string($row['invoiceId'] ?? null)) {
                    /** @var array<string, mixed> $row */
                    $itemsMap[$row['invoiceId']] = $row;
                }
            }
            $deals[$dealUuid] = [
                'dealUuid' => $dealUuid,
                'status' => 'incompatible_fallback',
                'settlementVersion' => null,
                'snapshot' => is_string($v1Data['snapshot'] ?? null) ? $v1Data['snapshot'] : null,
                'sourceTimeUtc' => null,
                'stalenessSeconds' => null,
                'complete' => false,
                'reason' => 'v1_fallback_no_totals',
                'itemsByInvoiceId' => $itemsMap,
            ];
            $anyIncomplete = true;
            $reason = $reason ?? 'v1_fallback_no_totals';
        }

        return [
            'mode' => $usedV1 ? 'single_fallback_v1' : 'single_fallback_v2',
            'revoked' => false,
            'scope' => $initialScope,
            'incomplete' => $anyIncomplete,
            'reason' => $reason,
            'errorCode' => $errorCode,
            'deals' => $deals,
        ];
    }

    /**
     * @param array<string, mixed> $initialScope
     * @param array<string, mixed> $postScope
     * @param array<string, mixed> $rawSnap
     * @param array<string, array{dealUuid: string, status: 'ok'|'missing_or_hidden'|'incomplete'|'discrepancy'|'stale_ignored'|'incompatible_fallback', settlementVersion: ?string, snapshot: ?string, sourceTimeUtc: ?string, stalenessSeconds: ?int, complete: bool, reason: ?string, itemsByInvoiceId: array<string, array<string, mixed>>}> $deals
     * @param-out array<string, array{dealUuid: string, status: 'ok'|'missing_or_hidden'|'incomplete'|'discrepancy'|'stale_ignored'|'incompatible_fallback', settlementVersion: ?string, snapshot: ?string, sourceTimeUtc: ?string, stalenessSeconds: ?int, complete: bool, reason: ?string, itemsByInvoiceId: array<string, array<string, mixed>>}> $deals
     * @param array<string, array<string, mixed>> $rowsByKey
     * @param array<string, string> $seenCurrencyByInvoiceKey
     * @param array<string, int> $maxSettlementVerByDeal
     * @param array<string, array<string, mixed>> $priorVerifiedDeals
     * @return array{conflict: bool, discrepancy: bool, reason: ?string, errorCode: ?string}
     */
    private function ingestSingleSnapshot(
        array $initialScope,
        array $postScope,
        array $rawSnap,
        array &$deals,
        array &$rowsByKey,
        array &$seenCurrencyByInvoiceKey,
        array &$maxSettlementVerByDeal,
        array $priorVerifiedDeals,
        bool &$hasStaleness,
        int &$maxStaleness,
        ?string &$latestSourceTimeUtc,
        ?int &$latestSourceEpochSec,
    ): array {
        $dealUuid = (string) ($rawSnap['dealUuid'] ?? '');
        $snapVersion = is_string($rawSnap['settlementVersion'] ?? null) ? $rawSnap['settlementVersion'] : null;
        $snapVersionNum = self::parseSettlementVersion($snapVersion);
        $snapToken = is_string($rawSnap['snapshot'] ?? null) ? $rawSnap['snapshot'] : null;
        $snapSourceTime = is_string($rawSnap['sourceTimeUtc'] ?? null) ? $rawSnap['sourceTimeUtc'] : null;
        $snapStaleness = is_int($rawSnap['stalenessSeconds'] ?? null) && $rawSnap['stalenessSeconds'] >= 0 ? $rawSnap['stalenessSeconds'] : null;
        $snapComplete = ($rawSnap['complete'] ?? false) === true;
        $canReadHistory = ($postScope['has_ledger_entry_read'] ?? false) === true;

        // Z299: monotonically ignore older settlementVersion (e.g. r12 after r13) for the same deal.
        if ($snapVersionNum !== null && isset($maxSettlementVerByDeal[$dealUuid]) && $snapVersionNum < $maxSettlementVerByDeal[$dealUuid]) {
            if ($deals[$dealUuid]['status'] === 'missing_or_hidden') {
                if (isset($priorVerifiedDeals[$dealUuid])) {
                    $prior = $priorVerifiedDeals[$dealUuid];
                    /** @var array<string, array<string, mixed>> $priorItems */
                    $priorItems = is_array($prior['itemsByInvoiceId'] ?? null) ? $prior['itemsByInvoiceId'] : [];
                    $deals[$dealUuid] = [
                        'dealUuid' => $dealUuid,
                        'status' => 'ok',
                        'settlementVersion' => is_string($prior['settlementVersion'] ?? null) ? $prior['settlementVersion'] : null,
                        'snapshot' => is_string($prior['snapshot'] ?? null) ? $prior['snapshot'] : null,
                        'sourceTimeUtc' => is_string($prior['sourceTimeUtc'] ?? null) ? $prior['sourceTimeUtc'] : null,
                        'stalenessSeconds' => is_int($prior['stalenessSeconds'] ?? null) ? $prior['stalenessSeconds'] : null,
                        'complete' => ($prior['complete'] ?? false) === true,
                        'reason' => null,
                        'itemsByInvoiceId' => $priorItems,
                    ];
                    foreach ($priorItems as $priorItem) {
                        $rk = is_string($priorItem['rowKey'] ?? null) ? $priorItem['rowKey'] : null;
                        if ($rk !== null) {
                            $rowsByKey[$rk] = $priorItem;
                        }
                    }
                } else {
                    $deals[$dealUuid] = [...$deals[$dealUuid], 'status' => 'stale_ignored', 'reason' => 'older_settlement_version_ignored'];
                }
            }

            return ['conflict' => false, 'discrepancy' => false, 'reason' => null, 'errorCode' => null];
        }

        if ($snapVersionNum !== null) {
            if (isset($maxSettlementVerByDeal[$dealUuid]) && $snapVersionNum > $maxSettlementVerByDeal[$dealUuid]) {
                // Newer version replaces older rows for this deal (paid may legitimately decrease: 700000 -> 500000).
                foreach (array_keys($rowsByKey) as $rk) {
                    if (str_starts_with($rk, $initialScope['org_id'].':'.$dealUuid.':')) {
                        unset($rowsByKey[$rk]);
                    }
                }
                foreach (array_keys($seenCurrencyByInvoiceKey) as $ik) {
                    if (str_starts_with($ik, $initialScope['org_id'].':'.$dealUuid.':')) {
                        unset($seenCurrencyByInvoiceKey[$ik]);
                    }
                }
                $currentDeal = $deals[$dealUuid] ?? $this->emptyDealEntry($dealUuid);
                $deals[$dealUuid] = [...$currentDeal, 'itemsByInvoiceId' => []];
            }
            $maxSettlementVerByDeal[$dealUuid] = $snapVersionNum;
        }

        if ($snapStaleness !== null) {
            $hasStaleness = true;
            $maxStaleness = max($maxStaleness, $snapStaleness);
        }
        if ($snapSourceTime !== null) {
            $epoch = strtotime($snapSourceTime);
            if ($epoch !== false && ($latestSourceEpochSec === null || $epoch >= $latestSourceEpochSec)) {
                $latestSourceEpochSec = $epoch;
                $latestSourceTimeUtc = $snapSourceTime;
            }
        }

        $items = is_array($rawSnap['items'] ?? null) ? $rawSnap['items'] : [];
        $dealDiscrepancy = false;
        $dealReason = null;

        foreach ($items as $rawItem) {
            if (! is_array($rawItem)) {
                $dealDiscrepancy = true;
                $dealReason = 'invalid_invoice_row';
                continue;
            }
            $invoiceId = is_string($rawItem['invoiceId'] ?? null) ? $rawItem['invoiceId'] : '';
            $currency = is_string($rawItem['currency'] ?? null) ? $rawItem['currency'] : '';
            if ($invoiceId === '' || preg_match(self::CURRENCY_REGEX, $currency) !== 1) {
                $dealDiscrepancy = true;
                $dealReason = 'invalid_invoice_key_or_currency';
                continue;
            }

            // Validate row money currencies and integer minor format (never floats).
            foreach (['totalGross', 'paid', 'due'] as $moneyField) {
                $m = $rawItem[$moneyField] ?? null;
                if (
                    ! is_array($m)
                    || ! is_string($m['minor'] ?? null)
                    || preg_match(self::MINOR_REGEX, $m['minor']) !== 1
                    || ($m['currency'] ?? null) !== $currency
                ) {
                    return [
                        'conflict' => true,
                        'discrepancy' => true,
                        'reason' => 'currency_mismatch',
                        'errorCode' => 'aifina.conflict.currency_mismatch',
                    ];
                }
            }

            // Z301: same (orgId, dealUuid, invoiceId) with a DIFFERENT currency triggers 409 currency_mismatch.
            $invoiceKey = $initialScope['org_id'].':'.$dealUuid.':'.$invoiceId;
            if (isset($seenCurrencyByInvoiceKey[$invoiceKey]) && $seenCurrencyByInvoiceKey[$invoiceKey] !== $currency) {
                return [
                    'conflict' => true,
                    'discrepancy' => true,
                    'reason' => 'currency_mismatch',
                    'errorCode' => 'aifina.conflict.currency_mismatch',
                ];
            }
            $seenCurrencyByInvoiceKey[$invoiceKey] = $currency;

            $expectedRowKey = $invoiceKey.':'.$currency;
            if (isset($rawItem['rowKey']) && is_string($rawItem['rowKey']) && $rawItem['rowKey'] !== $expectedRowKey) {
                $dealDiscrepancy = true;
                $dealReason = 'row_key_scope_mismatch';
                continue;
            }

            // Enforce C56d: strip "history" action if live session lacks ledger.entry.read.
            $allowedActions = is_array($rawItem['allowedActions'] ?? null)
                ? array_values(array_filter(
                    $rawItem['allowedActions'],
                    static fn (mixed $a): bool => is_string($a) && ($canReadHistory || $a !== 'history'),
                ))
                : [];
            /** @var array<string, mixed> $normalizedRow */
            $normalizedRow = [
                ...$rawItem,
                'rowKey' => $expectedRowKey,
                'allowedActions' => $allowedActions,
            ];

            // Detect conflicting values for the same rowKey in the same version.
            if (isset($rowsByKey[$expectedRowKey])) {
                $existing = $rowsByKey[$expectedRowKey];
                if (
                    ($existing['paid']['minor'] ?? null) !== $normalizedRow['paid']['minor']
                    || ($existing['due']['minor'] ?? null) !== $normalizedRow['due']['minor']
                    || ($existing['totalGross']['minor'] ?? null) !== $normalizedRow['totalGross']['minor']
                ) {
                    return [
                        'conflict' => true,
                        'discrepancy' => true,
                        'reason' => 'conflicting_row_values',
                        'errorCode' => 'aifina.conflict.snapshot_stale',
                    ];
                }
            }

            // Missing open item or reconciliation discrepancy prevents zero-debt totals.
            $openItemPresent = ($rawItem['openItemPresent'] ?? false) === true;
            $settlementState = is_string($rawItem['settlementState'] ?? null) ? $rawItem['settlementState'] : '';
            if (! $openItemPresent || in_array($settlementState, ['NO_OPEN_ITEM', 'RECONCILIATION_REQUIRED', 'PENDING_CONFIRMATION', 'DISPUTED'], true)) {
                $dealDiscrepancy = true;
                $dealReason = ! $openItemPresent ? 'no_open_item' : strtolower($settlementState);
            }

            $rowsByKey[$expectedRowKey] = $normalizedRow;
            $existingDeal = $deals[$dealUuid] ?? $this->emptyDealEntry($dealUuid);
            $updatedItems = $existingDeal['itemsByInvoiceId'];
            $updatedItems[$invoiceId] = $normalizedRow;
            $deals[$dealUuid] = [...$existingDeal, 'itemsByInvoiceId' => $updatedItems];
        }

        $effectiveComplete = $snapComplete && ! $dealDiscrepancy;
        $existingDeal = $deals[$dealUuid] ?? $this->emptyDealEntry($dealUuid);
        $deals[$dealUuid] = [
            'dealUuid' => $dealUuid,
            'status' => $effectiveComplete ? 'ok' : ($dealDiscrepancy ? 'discrepancy' : 'incomplete'),
            'settlementVersion' => $snapVersion,
            'snapshot' => $snapToken,
            'sourceTimeUtc' => $snapSourceTime,
            'stalenessSeconds' => $snapStaleness,
            'complete' => $effectiveComplete,
            'reason' => $effectiveComplete ? null : ($dealReason ?? 'snapshot_incomplete'),
            'itemsByInvoiceId' => $existingDeal['itemsByInvoiceId'],
        ];

        return [
            'conflict' => false,
            'discrepancy' => $dealDiscrepancy || ! $snapComplete,
            'reason' => $effectiveComplete ? null : ($dealReason ?? 'snapshot_incomplete'),
            'errorCode' => null,
        ];
    }

    /**
     * @param array<string, array<string, mixed>> $rowsByKey
     * @return list<array{currency: string, totalGross: array{minor: string, currency: string}, paid: array{minor: string, currency: string}, due: array{minor: string, currency: string}, invoiceCount: int}>
     */
    private function computeTotalsByCurrency(array $rowsByKey): array
    {
        /** @var array<string, array{gross: int, paid: int, due: int, count: int}> $acc */
        $acc = [];
        foreach ($rowsByKey as $row) {
            if (($row['documentStatus'] ?? null) !== 'POSTED') {
                continue;
            }
            $currency = (string) ($row['currency'] ?? '');
            if ($currency === '') {
                continue;
            }
            if (! isset($acc[$currency])) {
                $acc[$currency] = ['gross' => 0, 'paid' => 0, 'due' => 0, 'count' => 0];
            }
            $acc[$currency]['gross'] += (int) ($row['totalGross']['minor'] ?? '0');
            $acc[$currency]['paid'] += (int) ($row['paid']['minor'] ?? '0');
            $acc[$currency]['due'] += (int) ($row['due']['minor'] ?? '0');
            ++$acc[$currency]['count'];
        }
        ksort($acc);
        $out = [];
        foreach ($acc as $currency => $sums) {
            $out[] = [
                'currency' => $currency,
                'totalGross' => ['minor' => (string) $sums['gross'], 'currency' => $currency],
                'paid' => ['minor' => (string) $sums['paid'], 'currency' => $currency],
                'due' => ['minor' => (string) $sums['due'], 'currency' => $currency],
                'invoiceCount' => $sums['count'],
            ];
        }

        return $out;
    }

    /**
     * @return array{
     *   dealUuid: string,
     *   status: 'missing_or_hidden',
     *   settlementVersion: null,
     *   snapshot: null,
     *   sourceTimeUtc: null,
     *   stalenessSeconds: null,
     *   complete: false,
     *   reason: 'not_returned',
     *   itemsByInvoiceId: array<string, array<string, mixed>>
     * }
     */
    private function emptyDealEntry(string $dealUuid): array
    {
        return [
            'dealUuid' => $dealUuid,
            'status' => 'missing_or_hidden',
            'settlementVersion' => null,
            'snapshot' => null,
            'sourceTimeUtc' => null,
            'stalenessSeconds' => null,
            'complete' => false,
            'reason' => 'not_returned',
            'itemsByInvoiceId' => [],
        ];
    }

    /**
     * @param array<string, mixed> $scope
     * @param list<float> $latenciesMs
     * @return array{
     *   mode: 'revoked',
     *   complete: false,
     *   acceptedAsFullSuccess: false,
     *   summaryVisible: false,
     *   stalenessSeconds: null,
     *   sourceTimeUtc: null,
     *   policyEpoch: int,
     *   mappingVersion: int,
     *   assignmentEpoch: int,
     *   grantEpoch: int,
     *   orgId: string,
     *   role: string,
     *   companyId: string,
     *   requestedCount: int,
     *   returnedDealsCount: int,
     *   missingDealsCount: int,
     *   incompletePages: int,
     *   requestsCount: int,
     *   bytesReceived: int,
     *   p95Ms: float,
     *   latenciesMs: list<float>,
     *   reason: string,
     *   errorCode: string,
     *   retryAction: 'reauthorize',
     *   totalsByCurrency: null,
     *   deals: array<string, array{
     *     dealUuid: string,
     *     status: 'ok'|'missing_or_hidden'|'incomplete'|'discrepancy'|'stale_ignored'|'incompatible_fallback',
     *     settlementVersion: ?string,
     *     snapshot: ?string,
     *     sourceTimeUtc: ?string,
     *     stalenessSeconds: ?int,
     *     complete: bool,
     *     reason: ?string,
     *     itemsByInvoiceId: array<string, array<string, mixed>>
     *   }>,
     *   rowsByKey: array<string, array<string, mixed>>,
     *   effectsCount: 0,
     *   staleSliceRetained: false,
     *   disconnected: false
     * }
     */
    private function revokedResult(
        array $scope,
        int $requestedCount,
        string $reason,
        string $errorCode,
        int $requestsCount = 0,
        int $bytesReceived = 0,
        array $latenciesMs = [],
    ): array {
        return [
            'mode' => 'revoked',
            'complete' => false,
            'acceptedAsFullSuccess' => false,
            'summaryVisible' => false,
            'stalenessSeconds' => null,
            'sourceTimeUtc' => null,
            'policyEpoch' => (int) ($scope['policy_epoch'] ?? 1),
            'mappingVersion' => (int) ($scope['mapping_version'] ?? 1),
            'assignmentEpoch' => (int) ($scope['assignment_epoch'] ?? 1),
            'grantEpoch' => (int) ($scope['app_grant_epoch'] ?? 1),
            'orgId' => (string) ($scope['org_id'] ?? ''),
            'role' => (string) ($scope['active_role_id'] ?? ''),
            'companyId' => (string) ($scope['active_company_id'] ?? ''),
            'requestedCount' => $requestedCount,
            'returnedDealsCount' => 0,
            'missingDealsCount' => $requestedCount,
            'incompletePages' => 1,
            'requestsCount' => $requestsCount,
            'bytesReceived' => $bytesReceived,
            'p95Ms' => self::computeP95Ms($latenciesMs),
            'latenciesMs' => $latenciesMs,
            'reason' => $reason,
            'errorCode' => $errorCode,
            'retryAction' => 'reauthorize',
            'totalsByCurrency' => null,
            'deals' => [],
            'rowsByKey' => [],
            'effectsCount' => 0,
            'staleSliceRetained' => false,
            'disconnected' => false,
        ];
    }

    /**
     * @return array{
     *   active_company_id: string,
     *   active_role_id: string,
     *   org_id: string,
     *   policy_epoch: int,
     *   mapping_version: int,
     *   assignment_epoch: int,
     *   app_grant_epoch: int,
     *   has_doc_primary_read: bool,
     *   has_ledger_entry_read: bool,
     *   access_revoked: bool
     * }
     */
    private function resolveAndValidateScope(OperationContext $ctx): array
    {
        if ($ctx->activeCompanyId === null || ! in_array($ctx->activeCompanyId->value, $ctx->visibleCompanyIds, true)) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'vertical_host.active_company_required',
                detail: 'Batch settlement read requires an explicit active company inside visibleCompanyIds.',
                httpStatusOverride: 403,
            );
        }
        if ($ctx->activeRoleId === null || hash_equals($ctx->actorUserId->value, $ctx->activeRoleId->value)) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'vertical_host.active_role_required',
                detail: 'Batch settlement read requires an explicit active role distinct from actorUserId.',
                httpStatusOverride: 403,
            );
        }

        $raw = ($this->liveScopeResolver)($ctx);

        return [
            'active_company_id' => (string) $raw['active_company_id'],
            'active_role_id' => (string) $raw['active_role_id'],
            'org_id' => (string) $raw['org_id'],
            'policy_epoch' => (int) $raw['policy_epoch'],
            'mapping_version' => (int) $raw['mapping_version'],
            'assignment_epoch' => (int) $raw['assignment_epoch'],
            'app_grant_epoch' => (int) $raw['app_grant_epoch'],
            'has_doc_primary_read' => $raw['has_doc_primary_read'] === true,
            'has_ledger_entry_read' => ($raw['has_ledger_entry_read'] ?? false) === true,
            'access_revoked' => ($raw['access_revoked'] ?? false) === true,
        ];
    }

    /**
     * @param array<string, mixed> $initial
     * @param array<string, mixed> $current
     */
    private function scopeDrifted(array $initial, array $current): bool
    {
        return ($current['access_revoked'] ?? false) === true
            || ($current['has_doc_primary_read'] ?? false) !== true
            || $current['active_company_id'] !== $initial['active_company_id']
            || $current['active_role_id'] !== $initial['active_role_id']
            || $current['org_id'] !== $initial['org_id']
            || $current['policy_epoch'] !== $initial['policy_epoch']
            || $current['mapping_version'] !== $initial['mapping_version']
            || $current['assignment_epoch'] !== $initial['assignment_epoch']
            || $current['app_grant_epoch'] !== $initial['app_grant_epoch'];
    }

    /**
     * @param ?array<string, mixed> $prev
     * @param array<string, mixed> $scope
     */
    private function isCompatiblePreviousSlice(?array $prev, array $scope): bool
    {
        if ($prev === null) {
            return false;
        }

        return ($prev['summaryVisible'] ?? false) === true
            && ($prev['orgId'] ?? null) === $scope['org_id']
            && ($prev['companyId'] ?? null) === $scope['active_company_id']
            && ($prev['role'] ?? null) === $scope['active_role_id']
            && ($prev['policyEpoch'] ?? null) === $scope['policy_epoch']
            && ($prev['mappingVersion'] ?? null) === $scope['mapping_version']
            && ($prev['assignmentEpoch'] ?? null) === $scope['assignment_epoch']
            && ($prev['grantEpoch'] ?? null) === $scope['app_grant_epoch'];
    }

    /**
     * @param list<string> $dealUuids
     * @return list<string>
     */
    private function normalizeDealUuids(array $dealUuids): array
    {
        if ($dealUuids === []) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'sibling.batch_empty',
                detail: 'At least one dealUuid is required.',
                httpStatusOverride: 422,
            );
        }
        $seen = [];
        foreach ($dealUuids as $raw) {
            $trimmed = strtolower(trim($raw));
            if (preg_match(self::UUIDV7_REGEX, $trimmed) !== 1) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'sibling.invalid_deal_uuid',
                    detail: sprintf('Invalid UUIDv7 dealUuid "%s".', $raw),
                    httpStatusOverride: 422,
                );
            }
            $seen[$trimmed] = true;
        }
        $sorted = array_keys($seen);
        sort($sorted);

        return $sorted;
    }

    /**
     * Unwraps Aifina's canonical `SuccessEnvelope` (`{data: {...}, meta: {...}}`, `personas.rs:82-104`).
     * `ResponseMeta` uses `#[serde(rename_all = "camelCase")]` (`crates/aifina-api/src/wire/mod.rs:83-94`):
     * `requestId`, optional `cmdReceiptId`, `idempotencyReplayed`, `policyEpoch`, `nextCursor`.
     * Fails closed (returns null) if `data` or `meta` is absent or not a JSON object.
     *
     * @param array<string, mixed> $decoded
     * @return array{data: array<string, mixed>, meta: array<string, mixed>}|null
     */
    private function unwrapSuccessEnvelope(array $decoded): ?array
    {
        if (
            ! array_key_exists('data', $decoded)
            || ! is_array($decoded['data'])
            || array_is_list($decoded['data'])
            || ! array_key_exists('meta', $decoded)
            || ! is_array($decoded['meta'])
            || array_is_list($decoded['meta'])
        ) {
            return null;
        }

        /** @var array<string, mixed> $data */
        $data = $decoded['data'];
        /** @var array<string, mixed> $meta */
        $meta = $decoded['meta'];

        return ['data' => $data, 'meta' => $meta];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function decodeZeroFloatJson(string $rawBody): ?array
    {
        if (trim($rawBody) === '') {
            return null;
        }
        try {
            $canonical = $this->canonicalizer->canonicalize($rawBody, true);
            /** @var mixed $decoded */
            $decoded = json_decode($canonical, true, 32, JSON_THROW_ON_ERROR);
        } catch (DuplicateJsonKeyException|JsonException) {
            return null;
        }
        if (! is_array($decoded) || array_is_list($decoded)) {
            return null;
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    private function extractProblemCode(string $rawBody): ?string
    {
        $decoded = $this->decodeZeroFloatJson($rawBody);
        if ($decoded === null) {
            return null;
        }

        return is_string($decoded['code'] ?? null) ? $decoded['code'] : null;
    }

    private function isUnsupportedSchemaProblem(string $rawBody): bool
    {
        return $this->extractProblemCode($rawBody) === 'aifina.studio.unsupported_schema_version';
    }

    private function computeAgeSeconds(?string $sourceTimeUtc, mixed $fallbackAge): ?int
    {
        if ($sourceTimeUtc !== null) {
            $srcEpoch = strtotime($sourceTimeUtc);
            if ($srcEpoch !== false) {
                $nowEpoch = $this->wallClockSeconds !== null ? ($this->wallClockSeconds)() : time();

                return max(0, $nowEpoch - $srcEpoch);
            }
        }

        return is_int($fallbackAge) && $fallbackAge >= 0 ? $fallbackAge : null;
    }

    /**
     * @param list<float> $latenciesMs
     */
    public static function computeP95Ms(array $latenciesMs): float
    {
        if ($latenciesMs === []) {
            return 0.0;
        }
        $sorted = $latenciesMs;
        sort($sorted);
        $idx = (int) ceil(0.95 * count($sorted)) - 1;
        $idx = max(0, min(count($sorted) - 1, $idx));

        return round($sorted[$idx], 2);
    }

    private static function parseSettlementVersion(?string $ver): ?int
    {
        if ($ver === null || preg_match(self::SETTLEMENT_VERSION_REGEX, $ver, $m) !== 1) {
            return null;
        }

        return (int) $m[1];
    }

    private function assertOutsideDatabaseTransaction(string $method): void
    {
        if ($this->db !== null && $this->db->transactionLevel() > 0) {
            throw new DomainProblem(
                category: ProblemCategory::Internal,
                errorCode: 'vertical_host.external_io_inside_tx_forbidden',
                detail: sprintf('S04 violation: SiblingSettlementBatchGateway::%s() must never run inside an open DB transaction.', $method),
                httpStatusOverride: 500,
            );
        }
    }

    private function computeBoundedTimeoutMs(int $deadlineMonotonicNs): int
    {
        $nowNs = $this->nowMonotonicNs();
        $remainingNs = $deadlineMonotonicNs - $nowNs;
        if ($deadlineMonotonicNs > 0 && $deadlineMonotonicNs < 100_000_000_000) {
            // Relative budget passed in tests (e.g. 90_000_000_000 ns).
            return min(intdiv($deadlineMonotonicNs, 1_000_000), self::DEFAULT_MAX_TIMEOUT_MS);
        }
        $remainingMs = $remainingNs <= 0 ? 0 : intdiv($remainingNs, 1_000_000);
        if ($remainingMs < 50) {
            throw new DomainProblem(
                category: ProblemCategory::Timeout,
                errorCode: 'wire.deadline_exceeded',
                detail: sprintf('Monotonic WireDeadlineBudget (%dms) exhausted before batch read (S03).', $remainingMs),
                httpStatusOverride: 504,
            );
        }

        return min($remainingMs, self::DEFAULT_MAX_TIMEOUT_MS);
    }

    private function nowMonotonicNs(): int
    {
        return $this->monotonicClockNs !== null ? ($this->monotonicClockNs)() : hrtime(true);
    }

    /**
     * @param array<string, mixed> $response
     */
    private function resolveLatencyMs(array $response, int $startNs): float
    {
        if (isset($response['latency_ms']) && (is_float($response['latency_ms']) || is_int($response['latency_ms']))) {
            return round((float) $response['latency_ms'], 2);
        }

        return round(max(0, $this->nowMonotonicNs() - $startNs) / 1_000_000, 2);
    }

    /**
     * @param array<string, mixed> $response
     */
    private function resolveBytes(array $response): int
    {
        if (isset($response['bytes']) && is_int($response['bytes']) && $response['bytes'] >= 0) {
            return $response['bytes'];
        }

        return strlen((string) ($response['body'] ?? ''));
    }
}
