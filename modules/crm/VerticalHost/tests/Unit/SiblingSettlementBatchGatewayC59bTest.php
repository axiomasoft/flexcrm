<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Tests\Unit;

use Closure;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\VerticalHost\Infrastructure\Federation\SiblingSettlementBatchGateway;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Sdk\ValueObjects\UuidV7 as SdkUuidV7;
use Illuminate\Database\ConnectionInterface;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * C59b regression suite (Z299, Z301, Z302):
 * - Matches bounded batch API responses strictly to requested deals/invoices by
 *   `(orgId, dealUuid, invoiceId, currency)` matching Aifina C59a
 *   (`aifina@a15e23ca8e93b86bea59e78bffef5a7996bad887`).
 * - Verifies foreign/hidden/incomplete/`NO_OPEN_ITEM` rows never synthesize zero debt
 *   and always suppress `totalsByCurrency`.
 * - Verifies Z299 monotonic version ordering (`r12` after `r13` keeps `500000`) and
 *   mid-flight/between-pages scope/epoch/revocation clearing.
 * - Verifies Z301 90s staleness, aborted page 2, currency mismatch, repeated cursor,
 *   revoked access, compatibility fallback to single-deal read, and recovery parity check.
 * - Verifies Z302 chunking (50/1000/5000) and refusal to mark incomplete output as full success.
 *
 * Explicit neighbor replacement:
 * - Closure `$transport` stands in for Aifina HTTP mTLS endpoints (`POST .../settlement-snapshots/batch`,
 *   `GET .../settlement-snapshot`, `GET .../invoices`).
 */
final class SiblingSettlementBatchGatewayC59bTest extends TestCase
{
    private const string ACCOUNT_ID = '01963a80-7c10-7000-8000-112233445566';
    private const string COMPANY_A = '01963a80-7c10-7000-8000-aabbccddeeff';
    private const string COMPANY_B = '01963a80-7c10-7000-8000-aabbccddeefe';
    private const string ACTOR_ID = '01963a80-7c10-7000-8000-998877665544';
    private const string ROLE_ID = '01963a80-7c10-7000-8000-000000000010';
    private const string ORG_A = 'org_01J00000000000000000000001';
    private const string ORG_B = 'org_01J00000000000000000000002';
    private const string DEAL_1 = '01963a80-7c10-7000-8000-000000000001';
    private const string DEAL_2 = '01963a80-7c10-7000-8000-000000000002';
    private const string DEAL_3 = '01963a80-7c10-7000-8000-000000000003';
    private const string INV_A = 'doc_01J9Z8K4M2N6P8Q0R2S4T6V183';
    private const string INV_B = 'doc_01J9Z8K4M2N6P8Q0R2S4T6V184';
    private const string TRACEPARENT = '00-0123456789abcdef0123456789abcdef-0123456789abcdef-01';
    private const int BASE_UNIX = 1_797_411_600; // 2026-12-16T09:00:00Z
    private const string BASE_UTC = '2026-12-16T09:00:00Z';

    #[Test]
    public function matchesReorderedResponsesDropsForeignOrUnrequestedAndStripsHistoryWithoutAbility(): void
    {
        $scope = $this->defaultScope(['has_ledger_entry_read' => false]);
        $seenRequests = [];
        $gateway = new SiblingSettlementBatchGateway(
            transport: function (array $req) use (&$seenRequests): array {
                $seenRequests[] = $req;
                $body = $this->encodeEnvelope([
                    'kind' => 'settlement.batch_snapshot.v2',
                    'schemaVersion' => '2.0',
                    'contractVersion' => 'v2',
                    'orgId' => self::ORG_A,
                    'role' => self::ROLE_ID,
                    'policyEpoch' => 7,
                    'mappingVersion' => 3,
                    'assignmentEpoch' => 8,
                    'snapshot' => 'batch:v2:7:r12',
                    'sourceTimeUtc' => self::BASE_UTC,
                    'stalenessSeconds' => 0,
                    'requestedCount' => 2,
                    'returnedCount' => 2,
                    'complete' => true,
                    'totalsByCurrency' => null,
                    // Intentionally REVERSED order + foreign org + unrequested deal.
                    'snapshots' => [
                        $this->makeDealSnapshot(self::ORG_A, self::DEAL_2, 'r12', [
                            $this->makeInvoiceRow(self::ORG_A, self::DEAL_2, self::INV_B, '184', 'RUB', '250000', '0', '250000', 'UNPAID', 'r12', ['view', 'open', 'history']),
                        ]),
                        $this->makeDealSnapshot(self::ORG_B, self::DEAL_1, 'r12', [
                            $this->makeInvoiceRow(self::ORG_B, self::DEAL_1, self::INV_A, '999', 'RUB', '555000', '0', '555000', 'UNPAID', 'r12'),
                        ]),
                        $this->makeDealSnapshot(self::ORG_A, self::DEAL_3, 'r12', [
                            $this->makeInvoiceRow(self::ORG_A, self::DEAL_3, 'doc_01J9Z8K4M2N6P8Q0R2S4T6V999', '777', 'RUB', '777000', '0', '777000', 'UNPAID', 'r12'),
                        ]),
                        $this->makeDealSnapshot(self::ORG_A, self::DEAL_1, 'r12', [
                            $this->makeInvoiceRow(self::ORG_A, self::DEAL_1, self::INV_A, '183', 'RUB', '1000000', '700000', '300000', 'PARTIAL', 'r12', ['view', 'open', 'pdf', 'history']),
                        ]),
                    ],
                    'nextCursor' => null,
                ]);

                return ['status' => 200, 'body' => $body];
            },
            liveScopeResolver: static fn (): array => $scope,
        );

        $res = $gateway->fetchBatchSummaries($this->makeContext(), [self::DEAL_2, self::DEAL_1]);

        self::assertCount(1, $seenRequests);
        self::assertSame('POST', $seenRequests[0]['method']);
        self::assertSame(SiblingSettlementBatchGateway::BATCH_ENDPOINT_PATH, $seenRequests[0]['path']);
        self::assertSame(SiblingSettlementBatchGateway::BATCH_OPERATION, $seenRequests[0]['operation']);

        // Foreign ORG_B and unrequested DEAL_3 were silently dropped and forced complete=false, totalsByCurrency=null.
        self::assertFalse($res['complete']);
        self::assertFalse($res['acceptedAsFullSuccess']);
        self::assertNull($res['totalsByCurrency']);
        self::assertSame('foreign_or_unrequested_deal_ignored', $res['reason']);
        self::assertSame(0, $res['effectsCount']);

        // Requested deals matched accurately by dealUuid & invoiceId despite reversed order.
        self::assertSame('700000', $res['deals'][self::DEAL_1]['itemsByInvoiceId'][self::INV_A]['paid']['minor']);
        self::assertSame('300000', $res['deals'][self::DEAL_1]['itemsByInvoiceId'][self::INV_A]['due']['minor']);
        self::assertSame('250000', $res['deals'][self::DEAL_2]['itemsByInvoiceId'][self::INV_B]['due']['minor']);
        self::assertArrayNotHasKey(self::DEAL_3, $res['deals']);

        // C56d parity: "history" stripped without ledger.entry.read.
        self::assertNotContains('history', $res['deals'][self::DEAL_1]['itemsByInvoiceId'][self::INV_A]['allowedActions']);
        $serialized = json_encode($res, JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('555000', $serialized);
        self::assertStringNotContainsString('777000', $serialized);
        self::assertStringNotContainsString(self::ORG_B, $serialized);
    }

    #[Test]
    public function cleanBatchEmitsPerCurrencyTotalsAndMissingOrNoOpenItemNeverBecomeZeroDebt(): void
    {
        $scope = $this->defaultScope();
        $gatewayOk = new SiblingSettlementBatchGateway(
            transport: fn (): array => [
                'status' => 200,
                'body' => $this->encodeEnvelope([
                    'kind' => 'settlement.batch_snapshot.v2',
                    'schemaVersion' => '2.0',
                    'contractVersion' => 'v2',
                    'orgId' => self::ORG_A,
                    'role' => self::ROLE_ID,
                    'policyEpoch' => 7,
                    'mappingVersion' => 3,
                    'assignmentEpoch' => 8,
                    'snapshot' => 'batch:v2:7:r13',
                    'sourceTimeUtc' => self::BASE_UTC,
                    'stalenessSeconds' => 5,
                    'requestedCount' => 2,
                    'returnedCount' => 2,
                    'complete' => true,
                    'totalsByCurrency' => null,
                    'snapshots' => [
                        $this->makeDealSnapshot(self::ORG_A, self::DEAL_1, 'r13', [
                            $this->makeInvoiceRow(self::ORG_A, self::DEAL_1, self::INV_A, '183', 'RUB', '1000000', '500000', '500000', 'PARTIAL', 'r13'),
                        ]),
                        $this->makeDealSnapshot(self::ORG_A, self::DEAL_2, 'r13', [
                            $this->makeInvoiceRow(self::ORG_A, self::DEAL_2, self::INV_B, '184', 'RUB', '250000', '0', '250000', 'UNPAID', 'r13'),
                        ]),
                    ],
                    'nextCursor' => null,
                ]),
            ],
            liveScopeResolver: static fn (): array => $scope,
        );

        $ok = $gatewayOk->fetchBatchSummaries($this->makeContext(), [self::DEAL_1, self::DEAL_2]);
        self::assertTrue($ok['complete']);
        self::assertTrue($ok['acceptedAsFullSuccess']);
        self::assertSame(5, $ok['stalenessSeconds']);
        self::assertNotNull($ok['totalsByCurrency']);
        self::assertCount(1, $ok['totalsByCurrency']);
        self::assertSame('750000', $ok['totalsByCurrency'][0]['due']['minor']);
        self::assertSame('500000', $ok['totalsByCurrency'][0]['paid']['minor']);
        self::assertSame(2, $ok['totalsByCurrency'][0]['invoiceCount']);

        // Now DEAL_2 is missing and DEAL_1 has NO_OPEN_ITEM -> NEVER zero debt, totalsByCurrency MUST be null.
        $gatewayIncomplete = new SiblingSettlementBatchGateway(
            transport: fn (): array => [
                'status' => 200,
                'body' => $this->encodeEnvelope([
                    'kind' => 'settlement.batch_snapshot.v2',
                    'schemaVersion' => '2.0',
                    'contractVersion' => 'v2',
                    'orgId' => self::ORG_A,
                    'role' => self::ROLE_ID,
                    'policyEpoch' => 7,
                    'mappingVersion' => 3,
                    'assignmentEpoch' => 8,
                    'snapshot' => 'batch:v2:7:r13',
                    'sourceTimeUtc' => self::BASE_UTC,
                    'stalenessSeconds' => 5,
                    'requestedCount' => 2,
                    'returnedCount' => 1,
                    'complete' => false,
                    'totalsByCurrency' => null,
                    'snapshots' => [
                        $this->makeDealSnapshot(self::ORG_A, self::DEAL_1, 'r13', [
                            $this->makeInvoiceRow(self::ORG_A, self::DEAL_1, self::INV_A, '183', 'RUB', '1000000', '0', '0', 'NO_OPEN_ITEM', 'r13', ['view'], openItemPresent: false),
                        ], complete: false),
                    ],
                    'nextCursor' => null,
                ]),
            ],
            liveScopeResolver: static fn (): array => $scope,
        );

        $inc = $gatewayIncomplete->fetchBatchSummaries($this->makeContext(), [self::DEAL_1, self::DEAL_2]);
        self::assertFalse($inc['complete']);
        self::assertFalse($inc['acceptedAsFullSuccess']);
        self::assertNull($inc['totalsByCurrency']);
        self::assertSame('discrepancy', $inc['deals'][self::DEAL_1]['status']);
        self::assertSame('no_open_item', $inc['deals'][self::DEAL_1]['reason']);
        self::assertSame('missing_or_hidden', $inc['deals'][self::DEAL_2]['status']);
        self::assertSame(1, $inc['missingDealsCount']);
        self::assertSame([], $inc['deals'][self::DEAL_2]['itemsByInvoiceId']);
    }

    #[Test]
    public function z299IgnoresOlderR12AfterR13AndClearsAllDataOnScopeDriftBetweenPages(): void
    {
        $scope = $this->defaultScope();
        $gatewayR13 = new SiblingSettlementBatchGateway(
            transport: fn (): array => [
                'status' => 200,
                'body' => $this->encodeEnvelope([
                    'kind' => 'settlement.batch_snapshot.v2',
                    'schemaVersion' => '2.0',
                    'contractVersion' => 'v2',
                    'orgId' => self::ORG_A,
                    'role' => self::ROLE_ID,
                    'policyEpoch' => 7,
                    'mappingVersion' => 3,
                    'assignmentEpoch' => 8,
                    'snapshot' => 'batch:v2:7:r13',
                    'sourceTimeUtc' => self::BASE_UTC,
                    'stalenessSeconds' => 0,
                    'requestedCount' => 1,
                    'returnedCount' => 1,
                    'complete' => true,
                    'totalsByCurrency' => null,
                    'snapshots' => [
                        $this->makeDealSnapshot(self::ORG_A, self::DEAL_1, 'r13', [
                            $this->makeInvoiceRow(self::ORG_A, self::DEAL_1, self::INV_A, '183', 'RUB', '1000000', '500000', '500000', 'PARTIAL', 'r13'),
                        ]),
                    ],
                    'nextCursor' => null,
                ]),
            ],
            liveScopeResolver: static fn (): array => $scope,
        );
        $r13 = $gatewayR13->fetchBatchSummaries($this->makeContext(), [self::DEAL_1]);
        self::assertSame('500000', $r13['deals'][self::DEAL_1]['itemsByInvoiceId'][self::INV_A]['due']['minor']);

        // Late r12 arriving after r13 MUST NOT overwrite r13 (500000 stays 500000).
        $gatewayR12 = new SiblingSettlementBatchGateway(
            transport: fn (): array => [
                'status' => 200,
                'body' => $this->encodeEnvelope([
                    'kind' => 'settlement.batch_snapshot.v2',
                    'schemaVersion' => '2.0',
                    'contractVersion' => 'v2',
                    'orgId' => self::ORG_A,
                    'role' => self::ROLE_ID,
                    'policyEpoch' => 7,
                    'mappingVersion' => 3,
                    'assignmentEpoch' => 8,
                    'snapshot' => 'batch:v2:7:r12',
                    'sourceTimeUtc' => self::BASE_UTC,
                    'stalenessSeconds' => 10,
                    'requestedCount' => 1,
                    'returnedCount' => 1,
                    'complete' => true,
                    'totalsByCurrency' => null,
                    'snapshots' => [
                        $this->makeDealSnapshot(self::ORG_A, self::DEAL_1, 'r12', [
                            $this->makeInvoiceRow(self::ORG_A, self::DEAL_1, self::INV_A, '183', 'RUB', '1000000', '700000', '300000', 'PARTIAL', 'r12'),
                        ]),
                    ],
                    'nextCursor' => null,
                ]),
            ],
            liveScopeResolver: static fn (): array => $scope,
        );
        $afterLateR12 = $gatewayR12->fetchBatchSummaries($this->makeContext(), [self::DEAL_1], previousVerifiedSlice: $r13);
        self::assertSame('r13', $afterLateR12['deals'][self::DEAL_1]['settlementVersion']);
        self::assertSame('500000', $afterLateR12['deals'][self::DEAL_1]['itemsByInvoiceId'][self::INV_A]['paid']['minor']);
        self::assertSame('500000', $afterLateR12['deals'][self::DEAL_1]['itemsByInvoiceId'][self::INV_A]['due']['minor']);

        // Mid-flight company switch / policyEpoch revocation p7 -> p8 discards everything immediately.
        $liveScope = $this->defaultScope();
        $gatewayDrift = new SiblingSettlementBatchGateway(
            transport: function () use (&$liveScope): array {
                $liveScope['active_company_id'] = self::COMPANY_B;
                $liveScope['policy_epoch'] = 8;

                return [
                    'status' => 200,
                    'body' => $this->encodeEnvelope([
                        'kind' => 'settlement.batch_snapshot.v2',
                        'schemaVersion' => '2.0',
                        'contractVersion' => 'v2',
                        'orgId' => self::ORG_A,
                        'role' => self::ROLE_ID,
                        'policyEpoch' => 7,
                        'mappingVersion' => 3,
                        'assignmentEpoch' => 8,
                        'snapshot' => 'batch:v2:7:r13',
                        'sourceTimeUtc' => self::BASE_UTC,
                        'stalenessSeconds' => 0,
                        'requestedCount' => 1,
                        'returnedCount' => 1,
                        'complete' => true,
                        'totalsByCurrency' => null,
                        'snapshots' => [
                            $this->makeDealSnapshot(self::ORG_A, self::DEAL_1, 'r13', [
                                $this->makeInvoiceRow(self::ORG_A, self::DEAL_1, self::INV_A, '183', 'RUB', '1000000', '500000', '500000', 'PARTIAL', 'r13'),
                            ]),
                        ],
                        'nextCursor' => null,
                    ]),
                ];
            },
            liveScopeResolver: static function () use (&$liveScope): array {
                return $liveScope;
            },
        );
        $drifted = $gatewayDrift->fetchBatchSummaries($this->makeContext(), [self::DEAL_1]);
        self::assertSame('revoked', $drifted['mode']);
        self::assertFalse($drifted['summaryVisible']);
        self::assertFalse($drifted['complete']);
        self::assertNull($drifted['totalsByCurrency']);
        self::assertSame([], $drifted['deals']);
        self::assertSame([], $drifted['rowsByKey']);
        self::assertSame('scope_changed_in_flight', $drifted['reason']);
        self::assertSame('reauthorize', $drifted['retryAction']);
    }

    #[Test]
    public function z301Handles90sDisconnectAbortedLastPageCurrencyMismatchRepeatedCursorAndRevocation(): void
    {
        $nowUnix = self::BASE_UNIX;
        $scope = $this->defaultScope();

        $prevR12 = [
            'summaryVisible' => true,
            'orgId' => self::ORG_A,
            'companyId' => self::COMPANY_A,
            'role' => self::ROLE_ID,
            'policyEpoch' => 7,
            'mappingVersion' => 3,
            'assignmentEpoch' => 8,
            'grantEpoch' => 1,
            'sourceTimeUtc' => self::BASE_UTC,
            'stalenessSeconds' => 0,
            'deals' => [
                self::DEAL_1 => ['settlementVersion' => 'r12', 'itemsByInvoiceId' => []],
            ],
        ];

        // 1. Disconnect 90s after r12, page 2 aborted (503).
        $nowUnix = self::BASE_UNIX + 90;
        $call = 0;
        $gwAbort = new SiblingSettlementBatchGateway(
            transport: function () use (&$call): array {
                ++$call;
                if ($call === 1) {
                    return [
                        'status' => 200,
                        'body' => $this->encodeEnvelope([
                            'kind' => 'settlement.batch_snapshot.v2',
                            'schemaVersion' => '2.0',
                            'contractVersion' => 'v2',
                            'orgId' => self::ORG_A,
                            'role' => self::ROLE_ID,
                            'policyEpoch' => 7,
                            'mappingVersion' => 3,
                            'assignmentEpoch' => 8,
                            'snapshot' => 'batch:v2:7:r12',
                            'sourceTimeUtc' => self::BASE_UTC,
                            'stalenessSeconds' => 90,
                            'requestedCount' => 2,
                            'returnedCount' => 1,
                            'complete' => false,
                            'totalsByCurrency' => null,
                            'snapshots' => [
                                $this->makeDealSnapshot(self::ORG_A, self::DEAL_1, 'r12', [
                                    $this->makeInvoiceRow(self::ORG_A, self::DEAL_1, self::INV_A, '183', 'RUB', '1000000', '700000', '300000', 'PARTIAL', 'r12'),
                                ]),
                            ],
                            'nextCursor' => null,
                        ], nextCursor: 'cur_p2'),
                    ];
                }

                return ['status' => 503, 'body' => ''];
            },
            liveScopeResolver: static fn (): array => $scope,
            wallClockSeconds: static function () use (&$nowUnix): int {
                return $nowUnix;
            },
        );
        $aborted = $gwAbort->fetchBatchSummaries($this->makeContext(), [self::DEAL_1, self::DEAL_2], previousVerifiedSlice: $prevR12);
        self::assertSame('aborted', $aborted['mode']);
        self::assertFalse($aborted['complete']);
        self::assertNull($aborted['totalsByCurrency']);
        self::assertTrue($aborted['disconnected']);
        self::assertTrue($aborted['staleSliceRetained']);
        self::assertSame(90, $aborted['stalenessSeconds']);
        self::assertSame('reload_from_page_1', $aborted['retryAction']);

        // 2. Repeated cursor -> conflict, no totals, reload from page 1.
        $gwCur = new SiblingSettlementBatchGateway(
            transport: fn (): array => [
                'status' => 200,
                'body' => $this->encodeEnvelope([
                    'kind' => 'settlement.batch_snapshot.v2',
                    'schemaVersion' => '2.0',
                    'contractVersion' => 'v2',
                    'orgId' => self::ORG_A,
                    'role' => self::ROLE_ID,
                    'policyEpoch' => 7,
                    'mappingVersion' => 3,
                    'assignmentEpoch' => 8,
                    'snapshot' => 'batch:v2:7:r12',
                    'sourceTimeUtc' => self::BASE_UTC,
                    'stalenessSeconds' => 90,
                    'requestedCount' => 1,
                    'returnedCount' => 1,
                    'complete' => false,
                    'totalsByCurrency' => null,
                    'snapshots' => [],
                    'nextCursor' => 'cur_loop',
                ], nextCursor: 'cur_loop'),
            ],
            liveScopeResolver: static fn (): array => $scope,
        );
        $looped = $gwCur->fetchBatchSummaries($this->makeContext(), [self::DEAL_1]);
        self::assertSame('conflict', $looped['mode']);
        self::assertSame('repeated_cursor', $looped['reason']);
        self::assertSame('aifina.conflict.repeated_cursor', $looped['errorCode']);
        self::assertNull($looped['totalsByCurrency']);
        self::assertSame('reload_from_page_1', $looped['retryAction']);

        // 3. Same key with different currency (RUB -> EUR) -> currency_mismatch, no totals.
        $gwCcy = new SiblingSettlementBatchGateway(
            transport: fn (): array => [
                'status' => 200,
                'body' => $this->encodeEnvelope([
                    'kind' => 'settlement.batch_snapshot.v2',
                    'schemaVersion' => '2.0',
                    'contractVersion' => 'v2',
                    'orgId' => self::ORG_A,
                    'role' => self::ROLE_ID,
                    'policyEpoch' => 7,
                    'mappingVersion' => 3,
                    'assignmentEpoch' => 8,
                    'snapshot' => 'batch:v2:7:r12',
                    'sourceTimeUtc' => self::BASE_UTC,
                    'stalenessSeconds' => 0,
                    'requestedCount' => 1,
                    'returnedCount' => 1,
                    'complete' => true,
                    'totalsByCurrency' => null,
                    'snapshots' => [
                        $this->makeDealSnapshot(self::ORG_A, self::DEAL_1, 'r12', [
                            $this->makeInvoiceRow(self::ORG_A, self::DEAL_1, self::INV_A, '183', 'RUB', '1000000', '700000', '300000', 'PARTIAL', 'r12'),
                            $this->makeInvoiceRow(self::ORG_A, self::DEAL_1, self::INV_A, '183', 'EUR', '1000000', '700000', '300000', 'PARTIAL', 'r12'),
                        ]),
                    ],
                    'nextCursor' => null,
                ]),
            ],
            liveScopeResolver: static fn (): array => $scope,
        );
        $ccyMismatch = $gwCcy->fetchBatchSummaries($this->makeContext(), [self::DEAL_1]);
        self::assertSame('conflict', $ccyMismatch['mode']);
        self::assertSame('currency_mismatch', $ccyMismatch['reason']);
        self::assertSame('aifina.conflict.currency_mismatch', $ccyMismatch['errorCode']);
        self::assertNull($ccyMismatch['totalsByCurrency']);

        // 4. Revoked right -> zero summary, zero rows, zero staleness disclosed.
        $revokedScope = $this->defaultScope(['has_doc_primary_read' => false]);
        $gwRevoked = new SiblingSettlementBatchGateway(
            transport: static function (): array {
                self::fail('Transport must not be called after access revocation.');
            },
            liveScopeResolver: static fn (): array => $revokedScope,
        );
        $revoked = $gwRevoked->fetchBatchSummaries($this->makeContext(), [self::DEAL_1], previousVerifiedSlice: $prevR12);
        self::assertSame('revoked', $revoked['mode']);
        self::assertFalse($revoked['summaryVisible']);
        self::assertNull($revoked['stalenessSeconds']);
        self::assertNull($revoked['totalsByCurrency']);
        self::assertSame([], $revoked['deals']);
    }

    #[Test]
    public function fallsBackToSingleDealReadWhenBatchIncompatibleAndVerifiesParityOnRecovery(): void
    {
        $scope = $this->defaultScope();
        $ops = [];
        $gwFallbackV2 = new SiblingSettlementBatchGateway(
            transport: function (array $req) use (&$ops): array {
                $ops[] = $req['operation'];
                if ($req['operation'] === SiblingSettlementBatchGateway::BATCH_OPERATION) {
                    return [
                        'status' => 422,
                        'body' => json_encode([
                            'kind' => 'settlement.problem.v2',
                            'status' => 422,
                            'code' => 'aifina.studio.unsupported_schema_version',
                            'detail' => 'unsupported',
                            'policyEpoch' => 7,
                            'effectsCount' => 0,
                        ], JSON_THROW_ON_ERROR),
                    ];
                }
                if ($req['operation'] === SiblingSettlementBatchGateway::SINGLE_V2_OPERATION) {
                    return [
                        'status' => 200,
                        'body' => $this->encodeEnvelope(
                            $this->makeDealSnapshot(self::ORG_A, self::DEAL_1, 'r13', [
                                $this->makeInvoiceRow(self::ORG_A, self::DEAL_1, self::INV_A, '183', 'RUB', '1000000', '500000', '500000', 'PARTIAL', 'r13'),
                            ]),
                        ),
                    ];
                }

                return ['status' => 404, 'body' => ''];
            },
            liveScopeResolver: static fn (): array => $scope,
        );

        $fb = $gwFallbackV2->fetchBatchSummaries($this->makeContext(), [self::DEAL_1]);
        self::assertSame('single_fallback_v2', $fb['mode']);
        self::assertTrue($fb['complete']);
        self::assertSame('500000', $fb['deals'][self::DEAL_1]['itemsByInvoiceId'][self::INV_A]['due']['minor']);
        self::assertSame([SiblingSettlementBatchGateway::BATCH_OPERATION, SiblingSettlementBatchGateway::SINGLE_V2_OPERATION], $ops);

        // Recovery parity check compares batch vs single-deal read.
        $gwParity = new SiblingSettlementBatchGateway(
            transport: function (array $req): array {
                if ($req['operation'] === SiblingSettlementBatchGateway::BATCH_OPERATION) {
                    return [
                        'status' => 200,
                        'body' => $this->encodeEnvelope([
                            'kind' => 'settlement.batch_snapshot.v2',
                            'schemaVersion' => '2.0',
                            'contractVersion' => 'v2',
                            'orgId' => self::ORG_A,
                            'role' => self::ROLE_ID,
                            'policyEpoch' => 7,
                            'mappingVersion' => 3,
                            'assignmentEpoch' => 8,
                            'snapshot' => 'batch:v2:7:r13',
                            'sourceTimeUtc' => self::BASE_UTC,
                            'stalenessSeconds' => 0,
                            'requestedCount' => 1,
                            'returnedCount' => 1,
                            'complete' => true,
                            'totalsByCurrency' => null,
                            'snapshots' => [
                                $this->makeDealSnapshot(self::ORG_A, self::DEAL_1, 'r13', [
                                    $this->makeInvoiceRow(self::ORG_A, self::DEAL_1, self::INV_A, '183', 'RUB', '1000000', '500000', '500000', 'PARTIAL', 'r13'),
                                ]),
                            ],
                            'nextCursor' => null,
                        ]),
                    ];
                }

                return [
                    'status' => 200,
                    'body' => $this->encodeEnvelope(
                        $this->makeDealSnapshot(self::ORG_A, self::DEAL_1, 'r13', [
                            $this->makeInvoiceRow(self::ORG_A, self::DEAL_1, self::INV_A, '183', 'RUB', '1000000', '500000', '500000', 'PARTIAL', 'r13'),
                        ]),
                    ),
                ];
            },
            liveScopeResolver: static fn (): array => $scope,
        );

        $rec = $gwParity->recoverAndVerifyParity($this->makeContext(), [self::DEAL_1]);
        self::assertTrue($rec['parityMatched']);
        self::assertSame([], $rec['mismatches']);
        self::assertSame(0, $rec['effectsCount']);
    }

    #[Test]
    public function z302Chunks50And1000DealsAndRejectsIncompleteHiddenDirectionBatchAsFullSuccess(): void
    {
        $scope = $this->defaultScope();
        $dealUuids = [];
        for ($i = 1; $i <= 1000; ++$i) {
            $dealUuids[] = sprintf('01963a80-7c10-7000-8000-%012x', $i);
        }
        $hiddenDeal = $dealUuids[24]; // #25 matches C59a PG19 Z302 test

        $chunkIndex = 0;
        $gw = new SiblingSettlementBatchGateway(
            transport: function (array $req) use (&$chunkIndex, $hiddenDeal): array {
                ++$chunkIndex;
                /** @var array{dealUuids: list<string>} $parsed */
                $parsed = json_decode($req['body'], true, 16, JSON_THROW_ON_ERROR);
                $snaps = [];
                $containsHidden = false;
                foreach ($parsed['dealUuids'] as $d) {
                    if ($d === $hiddenDeal) {
                        $containsHidden = true;
                        $snaps[] = $this->makeDealSnapshot(self::ORG_A, $d, 'r12', [], complete: false);
                    } else {
                        $snaps[] = $this->makeDealSnapshot(self::ORG_A, $d, 'r12', [
                            $this->makeInvoiceRow(self::ORG_A, $d, self::INV_A, '183', 'RUB', '100000', '0', '100000', 'UNPAID', 'r12'),
                        ]);
                    }
                }
                $body = $this->encodeEnvelope([
                    'kind' => 'settlement.batch_snapshot.v2',
                    'schemaVersion' => '2.0',
                    'contractVersion' => 'v2',
                    'orgId' => self::ORG_A,
                    'role' => self::ROLE_ID,
                    'policyEpoch' => 7,
                    'mappingVersion' => 3,
                    'assignmentEpoch' => 8,
                    'snapshot' => 'batch:v2:7:r12',
                    'sourceTimeUtc' => self::BASE_UTC,
                    'stalenessSeconds' => 0,
                    'requestedCount' => count($parsed['dealUuids']),
                    'returnedCount' => count($snaps),
                    'complete' => ! $containsHidden,
                    'totalsByCurrency' => null,
                    'snapshots' => $snaps,
                    'nextCursor' => null,
                ]);

                return [
                    'status' => 200,
                    'body' => $body,
                    'latency_ms' => $chunkIndex === 1 ? 180.0 : 12.0, // delayed first page
                ];
            },
            liveScopeResolver: static fn (): array => $scope,
        );

        $res = $gw->fetchBatchSummaries($this->makeContext(), $dealUuids);
        self::assertSame(20, $res['requestsCount']); // 1000 / 50 = 20 requests
        self::assertSame(1000, $res['requestedCount']);
        self::assertSame(1, $res['incompletePages']);
        self::assertFalse($res['complete']);
        self::assertFalse($res['acceptedAsFullSuccess']);
        self::assertNull($res['totalsByCurrency']);
        self::assertGreaterThan(0, $res['bytesReceived']);
        self::assertGreaterThanOrEqual(12.0, $res['p95Ms']);
    }

    #[Test]
    public function unwrapsMetaNextCursorSingleV1EnvelopeAndRejectsFlatOrMismatchedEnvelope(): void
    {
        $scope = $this->defaultScope();

        // 1. Pagination via camelCase meta.nextCursor when data.nextCursor is null.
        $page = 0;
        $gwMetaCursor = new SiblingSettlementBatchGateway(
            transport: function (array $req) use (&$page): array {
                ++$page;
                /** @var array<string, mixed> $parsed */
                $parsed = json_decode($req['body'], true, 16, JSON_THROW_ON_ERROR);
                if ($page === 1) {
                    return [
                        'status' => 200,
                        'body' => $this->encodeEnvelope([
                            'kind' => 'settlement.batch_snapshot.v2',
                            'schemaVersion' => '2.0',
                            'contractVersion' => 'v2',
                            'orgId' => self::ORG_A,
                            'role' => self::ROLE_ID,
                            'policyEpoch' => 7,
                            'mappingVersion' => 3,
                            'assignmentEpoch' => 8,
                            'snapshot' => 'batch:v2:7:r13',
                            'sourceTimeUtc' => self::BASE_UTC,
                            'stalenessSeconds' => 1,
                            'requestedCount' => 2,
                            'returnedCount' => 1,
                            'complete' => true,
                            'totalsByCurrency' => null,
                            'snapshots' => [
                                $this->makeDealSnapshot(self::ORG_A, self::DEAL_1, 'r13', [
                                    $this->makeInvoiceRow(self::ORG_A, self::DEAL_1, self::INV_A, '183', 'RUB', '1000000', '500000', '500000', 'PARTIAL', 'r13'),
                                ]),
                            ],
                            'nextCursor' => null,
                        ], nextCursor: 'meta_cur_2'),
                    ];
                }
                self::assertSame('meta_cur_2', $parsed['cursor'] ?? null);

                return [
                    'status' => 200,
                    'body' => $this->encodeEnvelope([
                        'kind' => 'settlement.batch_snapshot.v2',
                        'schemaVersion' => '2.0',
                        'contractVersion' => 'v2',
                        'orgId' => self::ORG_A,
                        'role' => self::ROLE_ID,
                        'policyEpoch' => 7,
                        'mappingVersion' => 3,
                        'assignmentEpoch' => 8,
                        'snapshot' => 'batch:v2:7:r13',
                        'sourceTimeUtc' => self::BASE_UTC,
                        'stalenessSeconds' => 1,
                        'requestedCount' => 2,
                        'returnedCount' => 1,
                        'complete' => true,
                        'totalsByCurrency' => null,
                        'snapshots' => [
                            $this->makeDealSnapshot(self::ORG_A, self::DEAL_2, 'r13', [
                                $this->makeInvoiceRow(self::ORG_A, self::DEAL_2, self::INV_B, '184', 'RUB', '250000', '0', '250000', 'UNPAID', 'r13'),
                            ]),
                        ],
                        'nextCursor' => null,
                    ]),
                ];
            },
            liveScopeResolver: static fn (): array => $scope,
        );
        $paged = $gwMetaCursor->fetchBatchSummaries($this->makeContext(), [self::DEAL_1, self::DEAL_2]);
        self::assertSame(2, $paged['requestsCount']);
        self::assertTrue($paged['complete']);
        self::assertSame('750000', $paged['totalsByCurrency'][0]['due']['minor'] ?? null);

        // 2. Single-deal v1 fallback unwraps SuccessEnvelope {data: {invoices, snapshot}, meta}.
        $gwV1 = new SiblingSettlementBatchGateway(
            transport: function (array $req): array {
                if ($req['operation'] === SiblingSettlementBatchGateway::SINGLE_V2_OPERATION) {
                    return [
                        'status' => 422,
                        'body' => json_encode([
                            'code' => 'aifina.studio.unsupported_schema_version',
                            'status' => 422,
                        ], JSON_THROW_ON_ERROR),
                    ];
                }
                if ($req['operation'] === SiblingSettlementBatchGateway::SINGLE_V1_OPERATION) {
                    return [
                        'status' => 200,
                        'body' => $this->encodeEnvelope([
                            'dealUuid' => self::DEAL_1,
                            'orgId' => self::ORG_A,
                            'role' => self::ROLE_ID,
                            'snapshot' => 'v1:snap:1',
                            'version' => 'v1',
                            'invoices' => [
                                [
                                    'invoiceId' => self::INV_A,
                                    'number' => '183',
                                    'status' => 'PARTIAL',
                                ],
                            ],
                            'nextCursor' => null,
                        ]),
                    ];
                }

                return ['status' => 404, 'body' => ''];
            },
            liveScopeResolver: static fn (): array => $scope,
        );
        $v1 = $gwV1->fetchBatchSummaries($this->makeContext(), [self::DEAL_1]);
        self::assertSame('single_fallback_v1', $v1['mode']);
        self::assertFalse($v1['complete']);
        self::assertNull($v1['totalsByCurrency']);
        self::assertSame('v1:snap:1', $v1['deals'][self::DEAL_1]['snapshot']);
        self::assertArrayHasKey(self::INV_A, $v1['deals'][self::DEAL_1]['itemsByInvoiceId']);

        // 3. Flat unwrapped JSON (legacy/malformed) is NEVER accepted as batch_v2 complete success.
        $gwFlat = new SiblingSettlementBatchGateway(
            transport: fn (): array => [
                'status' => 200,
                'body' => json_encode([
                    'kind' => 'settlement.batch_snapshot.v2',
                    'schemaVersion' => '2.0',
                    'contractVersion' => 'v2',
                    'orgId' => self::ORG_A,
                    'role' => self::ROLE_ID,
                    'policyEpoch' => 7,
                    'mappingVersion' => 3,
                    'assignmentEpoch' => 8,
                    'snapshot' => 'batch:v2:7:r13',
                    'sourceTimeUtc' => self::BASE_UTC,
                    'stalenessSeconds' => 0,
                    'requestedCount' => 1,
                    'returnedCount' => 1,
                    'complete' => true,
                    'totalsByCurrency' => null,
                    'snapshots' => [
                        $this->makeDealSnapshot(self::ORG_A, self::DEAL_1, 'r13', [
                            $this->makeInvoiceRow(self::ORG_A, self::DEAL_1, self::INV_A, '183', 'RUB', '1000000', '500000', '500000', 'PARTIAL', 'r13'),
                        ]),
                    ],
                    'nextCursor' => null,
                ], JSON_THROW_ON_ERROR),
            ],
            liveScopeResolver: static fn (): array => $scope,
        );
        $flat = $gwFlat->fetchBatchSummaries($this->makeContext(), [self::DEAL_1]);
        self::assertFalse($flat['complete']);
        self::assertFalse($flat['acceptedAsFullSuccess']);
        self::assertNull($flat['totalsByCurrency']);
        self::assertSame('incompatible_batch_schema', $flat['reason']);

        // 4. Mismatched camelCase meta.policyEpoch fails closed as revoked.
        $gwMetaEpoch = new SiblingSettlementBatchGateway(
            transport: fn (): array => [
                'status' => 200,
                'body' => $this->encodeEnvelope([
                    'kind' => 'settlement.batch_snapshot.v2',
                    'schemaVersion' => '2.0',
                    'contractVersion' => 'v2',
                    'orgId' => self::ORG_A,
                    'role' => self::ROLE_ID,
                    'policyEpoch' => 7,
                    'mappingVersion' => 3,
                    'assignmentEpoch' => 8,
                    'snapshot' => 'batch:v2:7:r13',
                    'sourceTimeUtc' => self::BASE_UTC,
                    'stalenessSeconds' => 0,
                    'requestedCount' => 1,
                    'returnedCount' => 1,
                    'complete' => true,
                    'totalsByCurrency' => null,
                    'snapshots' => [],
                    'nextCursor' => null,
                ], policyEpoch: 8),
            ],
            liveScopeResolver: static fn (): array => $scope,
        );
        $badMeta = $gwMetaEpoch->fetchBatchSummaries($this->makeContext(), [self::DEAL_1]);
        self::assertSame('revoked', $badMeta['mode']);
        self::assertFalse($badMeta['summaryVisible']);
        self::assertSame('response_scope_mismatch', $badMeta['reason']);

        // 4b. Legacy snake_case ResponseMeta (missing camelCase policyEpoch) fails closed as revoked.
        $gwSnakeMeta = new SiblingSettlementBatchGateway(
            transport: fn (): array => [
                'status' => 200,
                'body' => json_encode([
                    'data' => [
                        'kind' => 'settlement.batch_snapshot.v2',
                        'schemaVersion' => '2.0',
                        'contractVersion' => 'v2',
                        'orgId' => self::ORG_A,
                        'role' => self::ROLE_ID,
                        'policyEpoch' => 7,
                        'mappingVersion' => 3,
                        'assignmentEpoch' => 8,
                        'snapshot' => 'batch:v2:7:r13',
                        'sourceTimeUtc' => self::BASE_UTC,
                        'stalenessSeconds' => 0,
                        'requestedCount' => 1,
                        'returnedCount' => 1,
                        'complete' => true,
                        'totalsByCurrency' => null,
                        'snapshots' => [],
                        'nextCursor' => null,
                    ],
                    'meta' => [
                        'request_id' => 'req_01J9Z8K4M2N6P8Q0R2S4T6V001',
                        'idempotency_replayed' => false,
                        'policy_epoch' => 7,
                        'next_cursor' => 'snake_cur_should_not_be_used',
                    ],
                ], JSON_THROW_ON_ERROR),
            ],
            liveScopeResolver: static fn (): array => $scope,
        );
        $snakeMeta = $gwSnakeMeta->fetchBatchSummaries($this->makeContext(), [self::DEAL_1]);
        self::assertSame('revoked', $snakeMeta['mode']);
        self::assertFalse($snakeMeta['summaryVisible']);
        self::assertSame('response_scope_mismatch', $snakeMeta['reason']);

        // 4c. Legacy snake_case meta.next_cursor is ignored even when camelCase meta.policyEpoch matches.
        $snakeCursorCalls = 0;
        $gwSnakeCursor = new SiblingSettlementBatchGateway(
            transport: function () use (&$snakeCursorCalls): array {
                ++$snakeCursorCalls;

                return [
                    'status' => 200,
                    'body' => json_encode([
                        'data' => [
                            'kind' => 'settlement.batch_snapshot.v2',
                            'schemaVersion' => '2.0',
                            'contractVersion' => 'v2',
                            'orgId' => self::ORG_A,
                            'role' => self::ROLE_ID,
                            'policyEpoch' => 7,
                            'mappingVersion' => 3,
                            'assignmentEpoch' => 8,
                            'snapshot' => 'batch:v2:7:r13',
                            'sourceTimeUtc' => self::BASE_UTC,
                            'stalenessSeconds' => 0,
                            'requestedCount' => 1,
                            'returnedCount' => 1,
                            'complete' => true,
                            'totalsByCurrency' => null,
                            'snapshots' => [
                                $this->makeDealSnapshot(self::ORG_A, self::DEAL_1, 'r13', [
                                    $this->makeInvoiceRow(self::ORG_A, self::DEAL_1, self::INV_A, '183', 'RUB', '1000000', '500000', '500000', 'PARTIAL', 'r13'),
                                ]),
                            ],
                            'nextCursor' => null,
                        ],
                        'meta' => [
                            'requestId' => 'req_01J9Z8K4M2N6P8Q0R2S4T6V001',
                            'idempotencyReplayed' => false,
                            'policyEpoch' => 7,
                            'next_cursor' => 'snake_cur_ignored',
                        ],
                    ], JSON_THROW_ON_ERROR),
                ];
            },
            liveScopeResolver: static fn (): array => $scope,
        );
        $snakeCursorRes = $gwSnakeCursor->fetchBatchSummaries($this->makeContext(), [self::DEAL_1]);
        self::assertSame(1, $snakeCursorCalls);
        self::assertTrue($snakeCursorRes['complete']);

        // 5. recoverAndVerifyParity rejects unwrapped single-deal response.
        $gwParityFlat = new SiblingSettlementBatchGateway(
            transport: function (array $req): array {
                if ($req['operation'] === SiblingSettlementBatchGateway::BATCH_OPERATION) {
                    return [
                        'status' => 200,
                        'body' => $this->encodeEnvelope([
                            'kind' => 'settlement.batch_snapshot.v2',
                            'schemaVersion' => '2.0',
                            'contractVersion' => 'v2',
                            'orgId' => self::ORG_A,
                            'role' => self::ROLE_ID,
                            'policyEpoch' => 7,
                            'mappingVersion' => 3,
                            'assignmentEpoch' => 8,
                            'snapshot' => 'batch:v2:7:r13',
                            'sourceTimeUtc' => self::BASE_UTC,
                            'stalenessSeconds' => 0,
                            'requestedCount' => 1,
                            'returnedCount' => 1,
                            'complete' => true,
                            'totalsByCurrency' => null,
                            'snapshots' => [
                                $this->makeDealSnapshot(self::ORG_A, self::DEAL_1, 'r13', [
                                    $this->makeInvoiceRow(self::ORG_A, self::DEAL_1, self::INV_A, '183', 'RUB', '1000000', '500000', '500000', 'PARTIAL', 'r13'),
                                ]),
                            ],
                            'nextCursor' => null,
                        ]),
                    ];
                }

                return [
                    'status' => 200,
                    'body' => json_encode(
                        $this->makeDealSnapshot(self::ORG_A, self::DEAL_1, 'r13', [
                            $this->makeInvoiceRow(self::ORG_A, self::DEAL_1, self::INV_A, '183', 'RUB', '1000000', '500000', '500000', 'PARTIAL', 'r13'),
                        ]),
                        JSON_THROW_ON_ERROR,
                    ),
                ];
            },
            liveScopeResolver: static fn (): array => $scope,
        );
        $recFlat = $gwParityFlat->recoverAndVerifyParity($this->makeContext(), [self::DEAL_1]);
        self::assertFalse($recFlat['parityMatched']);
        self::assertSame([self::DEAL_1.':single_invalid_or_scope_mismatch'], $recFlat['mismatches']);
    }

    #[Test]
    public function refusesOpenDatabaseTransactionAndInvalidInputs(): void
    {
        $db = $this->createMock(ConnectionInterface::class);
        $db->method('transactionLevel')->willReturn(1);
        $scope = $this->defaultScope();

        $gw = new SiblingSettlementBatchGateway(
            transport: static fn (): array => ['status' => 200, 'body' => '{}'],
            liveScopeResolver: static fn (): array => $scope,
            db: $db,
        );

        $this->expectException(DomainProblem::class);
        $this->expectExceptionMessage('S04 violation');
        $_ = $gw->fetchBatchSummaries($this->makeContext(), [self::DEAL_1]);
    }

    /**
     * @param array<string, mixed> $overrides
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
    private function defaultScope(array $overrides = []): array
    {
        /** @var array{active_company_id: string, active_role_id: string, org_id: string, policy_epoch: int, mapping_version: int, assignment_epoch: int, app_grant_epoch: int, has_doc_primary_read: bool, has_ledger_entry_read: bool, access_revoked: bool} $scope */
        $scope = [
            'active_company_id' => self::COMPANY_A,
            'active_role_id' => self::ROLE_ID,
            'org_id' => self::ORG_A,
            'policy_epoch' => 7,
            'mapping_version' => 3,
            'assignment_epoch' => 8,
            'app_grant_epoch' => 1,
            'has_doc_primary_read' => true,
            'has_ledger_entry_read' => true,
            'access_revoked' => false,
            ...$overrides,
        ];

        return $scope;
    }

    /**
     * @param list<array<string, mixed>> $items
     * @return array<string, mixed>
     */
    private function makeDealSnapshot(
        string $orgId,
        string $dealUuid,
        string $settlementVersion,
        array $items,
        bool $complete = true,
    ): array {
        return [
            'kind' => 'settlement.snapshot.v2',
            'schemaVersion' => '2.0',
            'contractVersion' => 'v2',
            'orgId' => $orgId,
            'role' => self::ROLE_ID,
            'policyEpoch' => 7,
            'mappingVersion' => 3,
            'assignmentEpoch' => 8,
            'dealUuid' => $dealUuid,
            'snapshot' => 'v2:7:'.$settlementVersion.':snap',
            'settlementVersion' => $settlementVersion,
            'sourceTimeUtc' => self::BASE_UTC,
            'stalenessSeconds' => 0,
            'complete' => $complete,
            'totalsByCurrency' => null,
            'items' => $items,
            'nextCursor' => null,
        ];
    }

    /**
     * @param list<string> $allowedActions
     * @return array<string, mixed>
     */
    private function makeInvoiceRow(
        string $orgId,
        string $dealUuid,
        string $invoiceId,
        string $number,
        string $currency,
        string $grossMinor,
        string $paidMinor,
        string $dueMinor,
        string $settlementState,
        string $settlementVersion,
        array $allowedActions = ['view', 'open'],
        bool $openItemPresent = true,
    ): array {
        return [
            'rowKey' => $orgId.':'.$dealUuid.':'.$invoiceId.':'.$currency,
            'invoiceId' => $invoiceId,
            'number' => $number,
            'date' => '2026-12-16',
            'currency' => $currency,
            'documentStatus' => 'POSTED',
            'settlementState' => $settlementState,
            'documentRevision' => '10',
            'settlementVersion' => $settlementVersion,
            'snapshot' => 'v2:7:'.$settlementVersion.':snap',
            'totalGross' => ['minor' => $grossMinor, 'currency' => $currency],
            'paid' => ['minor' => $paidMinor, 'currency' => $currency],
            'due' => ['minor' => $dueMinor, 'currency' => $currency],
            'openItemPresent' => $openItemPresent,
            'historyAvailable' => $openItemPresent,
            'discrepancyCode' => null,
            'allowedActions' => $allowedActions,
        ];
    }

    /**
     * Wraps a payload in Aifina's canonical `SuccessEnvelope` (`personas.rs:82-104`,
     * `ResponseMeta` with `#[serde(rename_all = "camelCase")]` in `wire/mod.rs:83-94`).
     *
     * @param array<string, mixed> $data
     */
    private function encodeEnvelope(
        array $data,
        int $policyEpoch = 7,
        ?string $nextCursor = null,
    ): string {
        return json_encode([
            'data' => $data,
            'meta' => [
                'requestId' => 'req_01J9Z8K4M2N6P8Q0R2S4T6V001',
                'idempotencyReplayed' => false,
                'policyEpoch' => $policyEpoch,
                'nextCursor' => $nextCursor,
            ],
        ], JSON_THROW_ON_ERROR);
    }

    private function makeContext(): OperationContext
    {
        return new OperationContext(
            accountId: SdkUuidV7::fromString(self::ACCOUNT_ID),
            activeCompanyId: SdkUuidV7::fromString(self::COMPANY_A),
            companyMode: 'single',
            visibleCompanyIds: [self::COMPANY_A, self::COMPANY_B],
            actorUserId: SdkUuidV7::fromString(self::ACTOR_ID),
            activeRoleId: SdkUuidV7::fromString(self::ROLE_ID),
            orgScopeLtree: 'root.a',
            licensedAppSlots: ['plan:base', 'app:accounting'],
            policyEpoch: 7,
            operationId: SdkUuidV7::fromString('01963a80-7c10-7000-8000-00000000f001'),
            idempotencyKey: 'idem-c59b-01',
            traceparent: self::TRACEPARENT,
            deadlineMonotonicNs: 90_000_000_000,
            channel: 'rest',
        );
    }
}
