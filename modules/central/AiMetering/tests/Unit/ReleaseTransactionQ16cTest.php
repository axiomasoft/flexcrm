<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AiMetering\Tests\Unit;

use Closure;
use ControLLM\Contracts\Data\RateCardEntry;
use ControLLM\Contracts\Data\RateCardSnapshot;
use ControLLM\Contracts\Exceptions\UnprovableUpperBoundException;
use ControLLM\Contracts\Math\DualValuationCalculator;
use ControLLM\Contracts\Math\OutputClampingCalculator as ModelClamping;
use DateTimeImmutable;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Wire\Client\WireDeadlineBudget;
use FlexCrm\Modules\AiMetering\Application\Actions\ReleaseCreditsAction;
use FlexCrm\Modules\AiMetering\Application\Ports\CreditReservations;
use FlexCrm\Modules\AiMetering\Application\Ports\MeteringLedger;
use FlexCrm\Modules\AiMetering\Application\Ports\RateCards;
use FlexCrm\Modules\AiMetering\Application\Services\MeteringReservation;
use FlexCrm\Modules\AiMetering\Application\Services\QuoteCredits;
use FlexCrm\Modules\AiMetering\Domain\MeteringRequest;
use FlexCrm\Modules\AiMetering\Domain\MeteringScope;
use FlexCrm\Modules\AiMetering\Domain\OutputClampingCalculator;
use FlexCrm\Modules\AiMetering\Domain\Problems\AiMeteringProblems;
use Illuminate\Config\Repository;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;

final class ReleaseTransactionQ16cTest extends TestCase
{
    private const string RESERVATION = '019457fe-1bd9-7eff-a2b6-1d3401b7c401';

    public function test_missing_no_effect_evidence_and_stale_version_are_rejected_without_changing_balance(): void
    {
        $scope = new MeteringScope('019457fe-1bd9-7eff-a2b6-1d3401b7c101', '019457fe-1bd9-7eff-a2b6-1d3401b7c102', 'q16c');
        $attempt = 'q16c-attempt-1';
        $evidence = hash('sha256', 'q16c-provider-no-effect');

        $committed = [
            'record' => (object) [
                'id' => '019457fe-1bd9-7eff-a2b6-1d3401b7c301',
                'account_id' => $scope->account,
                'company_id' => $scope->company,
                'incarnation' => $scope->incarnation,
                'attempt_key' => $attempt,
                'state' => 'unknown',
                'tariffler_reservation_id' => self::RESERVATION,
                'dispatch_fence' => 2,
                'pinned_receipt_sha256' => null,
            ],
            'intent' => null,
            'available' => 99_500,
            'held' => 500,
        ];
        $working = null;
        $inTransaction = false;

        $ledger = $this->createMock(MeteringLedger::class);
        $ledger->method('record')->willReturnCallback(static function () use (&$committed, &$working): stdClass {
            $state = $working ?? $committed;

            return clone $state['record'];
        });
        $ledger->method('intent')->willReturnCallback(static function (stdClass $record, string $kind) use (&$committed, &$working): ?stdClass {
            if ($kind !== 'release') {
                return null;
            }
            $state = $working ?? $committed;

            return $state['intent'] === null ? null : clone $state['intent'];
        });
        $ledger->method('prepare')->willReturnCallback(static function (stdClass $record, MeteringRequest $req, string $kind, array $data = []) use (&$working): stdClass {
            if ($working['intent'] === null) {
                $working['intent'] = (object) [
                    'id' => '019457fe-1bd9-7eff-a2b6-1d3401b7c302',
                    'metering_record_id' => $record->id,
                    'effect_kind' => $kind,
                    'external_effect_key' => $req->scope->effectKey($record->attempt_key, $kind),
                    'request_sha256' => $req->digest,
                    'request' => $data,
                    'result' => null,
                    'state' => 'pending',
                ];
            }
            if (!hash_equals($working['intent']->request_sha256, $req->digest)) {
                throw AiMeteringProblems::conflict();
            }

            return clone $working['intent'];
        });
        $ledger->method('update')->willReturnCallback(static function (stdClass $record, string $state) use (&$working): void {
            $working['record']->state = $state;
            $record->state = $state;
        });
        $ledger->method('finish')->willReturnCallback(static function (stdClass $intent, array $result) use (&$working): void {
            $working['intent']->state = 'succeeded';
            $working['intent']->result = $result;
        });
        $ledger->method('transaction')->willReturnCallback(static function ($s, $a, $d, Closure $work) use (&$committed, &$working, &$inTransaction): mixed {
            self::assertFalse($inTransaction);
            $working = [
                'record' => clone $committed['record'],
                'intent' => $committed['intent'] === null ? null : clone $committed['intent'],
                'available' => $committed['available'],
                'held' => $committed['held'],
            ];
            $inTransaction = true;
            try {
                $result = $work();
                $committed = $working;

                return $result;
            } finally {
                $inTransaction = false;
                $working = null;
            }
        });

        $credits = $this->createMock(CreditReservations::class);
        $credits->method('current')->willReturn((object) [
            'id' => self::RESERVATION,
            'state' => 'pending_reconciliation',
            'state_version' => 3,
            'fence' => 2,
            'dispatch_attempt' => $attempt,
        ]);
        // Only called on the stale-version check (never on missing-evidence or stale-fence rejections).
        $credits->expects($this->once())->method('prepareRelease')->willReturnCallback(
            static function (MeteringScope $s, stdClass $row, string $key, ?string $ev) use ($evidence, &$inTransaction): Closure {
                self::assertFalse($inTransaction, 'prepareRelease must authorize outside DB transaction.');
                self::assertSame($evidence, $ev);
                self::assertSame(3, $row->state_version);

                return static function () use (&$inTransaction): bool {
                    self::assertTrue($inTransaction, 'Prepared release closure must execute inside active client transaction.');

                    // Simulate Tariffler rejecting due to stale state_version / concurrent revision.
                    return false;
                };
            }
        );

        $action = new ReleaseCreditsAction($ledger, new MeteringReservation($ledger), $credits);

        // 1. Release without no_effect_evidence on an unknown (dispatched) hold -> 409 conflict.
        $noEvidence = new MeteringRequest($scope, hash('sha256', 'no-evidence'), WireDeadlineBudget::start(5_000), [
            'reservation_id' => self::RESERVATION,
            'attempt_key' => $attempt,
        ]);
        try {
            $action->execute($noEvidence);
            self::fail('Release without no_effect_evidence on unknown reservation must fail.');
        } catch (DomainProblem $problem) {
            self::assertSame(409, $problem->httpStatus());
        }
        self::assertSame('unknown', $committed['record']->state);
        self::assertNull($committed['intent']);
        self::assertSame(99_500, $committed['available']);
        self::assertSame(500, $committed['held']);

        // 2. Release with stale dispatch_fence -> 409 conflict.
        $staleFence = new MeteringRequest($scope, hash('sha256', 'stale-fence'), WireDeadlineBudget::start(5_000), [
            'reservation_id' => self::RESERVATION,
            'attempt_key' => $attempt,
            'dispatch_fence' => 1,
            'no_effect_evidence' => $evidence,
        ]);
        try {
            $action->execute($staleFence);
            self::fail('Release with stale dispatch_fence must fail.');
        } catch (DomainProblem $problem) {
            self::assertSame(409, $problem->httpStatus());
        }
        self::assertSame('unknown', $committed['record']->state);
        self::assertNull($committed['intent']);
        self::assertSame(99_500, $committed['available']);
        self::assertSame(500, $committed['held']);

        // 3. Release with valid evidence and fence, rejected by Tariffler CAS (stale state_version) -> 503 unavailable.
        $staleVersion = new MeteringRequest($scope, hash('sha256', 'stale-version'), WireDeadlineBudget::start(5_000), [
            'reservation_id' => self::RESERVATION,
            'attempt_key' => $attempt,
            'dispatch_fence' => 2,
            'no_effect_evidence' => $evidence,
        ]);
        try {
            $action->execute($staleVersion);
            self::fail('Release rejected by stale state_version must fail closed.');
        } catch (DomainProblem $problem) {
            self::assertSame(503, $problem->httpStatus());
        }
        self::assertSame('release_pending', $committed['record']->state);
        self::assertSame('pending', $committed['intent']->state);
        self::assertSame(99_500, $committed['available']);
        self::assertSame(500, $committed['held']);
    }

    public function test_pre_commit_abort_rolls_back_both_effects_and_post_commit_replay_does_not_add_balance(): void
    {
        $scope = new MeteringScope('019457fe-1bd9-7eff-a2b6-1d3401b7c101', '019457fe-1bd9-7eff-a2b6-1d3401b7c102', 'q16c');
        $attempt = 'q16c-attempt-2';
        $evidence = hash('sha256', 'q16c-no-effect-valid');

        $committed = [
            'record' => (object) [
                'id' => '019457fe-1bd9-7eff-a2b6-1d3401b7c311',
                'account_id' => $scope->account,
                'company_id' => $scope->company,
                'incarnation' => $scope->incarnation,
                'attempt_key' => $attempt,
                'state' => 'unknown',
                'tariffler_reservation_id' => self::RESERVATION,
                'dispatch_fence' => 2,
                'pinned_receipt_sha256' => null,
            ],
            'intent' => null,
            'hold_state' => 'pending_reconciliation',
            'available' => 99_500,
            'held' => 500,
            'release_movements' => 0,
        ];
        $working = null;
        $inTransaction = false;
        $abortAfterRelease = true;

        $ledger = $this->createMock(MeteringLedger::class);
        $ledger->method('record')->willReturnCallback(static function () use (&$committed, &$working): stdClass {
            $state = $working ?? $committed;

            return clone $state['record'];
        });
        $ledger->method('intent')->willReturnCallback(static function (stdClass $record, string $kind) use (&$committed, &$working): ?stdClass {
            if ($kind !== 'release') {
                return null;
            }
            $state = $working ?? $committed;

            return $state['intent'] === null ? null : clone $state['intent'];
        });
        $ledger->method('prepare')->willReturnCallback(static function (stdClass $record, MeteringRequest $req, string $kind, array $data = []) use (&$working): stdClass {
            if ($working['intent'] === null) {
                $working['intent'] = (object) [
                    'id' => '019457fe-1bd9-7eff-a2b6-1d3401b7c312',
                    'metering_record_id' => $record->id,
                    'effect_kind' => $kind,
                    'external_effect_key' => $req->scope->effectKey($record->attempt_key, $kind),
                    'request_sha256' => $req->digest,
                    'request' => $data,
                    'result' => null,
                    'state' => 'pending',
                ];
            }

            return clone $working['intent'];
        });
        $ledger->method('update')->willReturnCallback(static function (stdClass $record, string $state) use (&$working, &$abortAfterRelease): void {
            if ($state === 'released' && $abortAfterRelease) {
                $abortAfterRelease = false;
                throw new RuntimeException('Simulated pre-commit abort after Tariffler release.');
            }
            $working['record']->state = $state;
            $record->state = $state;
        });
        $ledger->method('finish')->willReturnCallback(static function (stdClass $intent, array $result) use (&$working): void {
            $working['intent']->state = 'succeeded';
            $working['intent']->result = $result;
        });
        $ledger->method('transaction')->willReturnCallback(static function ($s, $a, $d, Closure $work) use (&$committed, &$working, &$inTransaction): mixed {
            self::assertFalse($inTransaction);
            $working = [
                'record' => clone $committed['record'],
                'intent' => $committed['intent'] === null ? null : clone $committed['intent'],
                'hold_state' => $committed['hold_state'],
                'available' => $committed['available'],
                'held' => $committed['held'],
                'release_movements' => $committed['release_movements'],
            ];
            $inTransaction = true;
            try {
                $result = $work();
                $committed = $working;

                return $result;
            } finally {
                $inTransaction = false;
                $working = null;
            }
        });

        $credits = $this->createMock(CreditReservations::class);
        $credits->method('current')->willReturnCallback(static function () use (&$committed, $attempt): stdClass {
            return (object) [
                'id' => self::RESERVATION,
                'state' => $committed['hold_state'],
                'state_version' => 3,
                'fence' => 2,
                'dispatch_attempt' => $attempt,
            ];
        });
        $prepareCalls = 0;
        $credits->expects($this->exactly(2))->method('prepareRelease')->willReturnCallback(
            static function (MeteringScope $s, stdClass $row, string $key, ?string $ev) use (&$working, &$inTransaction, &$prepareCalls): Closure {
                self::assertFalse($inTransaction);
                $prepareCalls++;

                return static function () use (&$working, &$inTransaction): bool {
                    self::assertTrue($inTransaction);
                    $working['hold_state'] = 'released';
                    $working['available'] += 500;
                    $working['held'] -= 500;
                    $working['release_movements']++;

                    return true;
                };
            }
        );

        $action = new ReleaseCreditsAction($ledger, new MeteringReservation($ledger), $credits);
        $request = new MeteringRequest($scope, hash('sha256', 'valid-release'), WireDeadlineBudget::start(5_000), [
            'reservation_id' => self::RESERVATION,
            'attempt_key' => $attempt,
            'dispatch_fence' => 2,
            'no_effect_evidence' => $evidence,
        ]);

        // 1. Pre-commit abort after port release: both Tariffler and AiMetering effects roll back.
        try {
            $action->execute($request);
            self::fail('Expected pre-commit abort.');
        } catch (RuntimeException $e) {
            self::assertSame('Simulated pre-commit abort after Tariffler release.', $e->getMessage());
        }
        self::assertSame('pending_reconciliation', $committed['hold_state']);
        self::assertSame(99_500, $committed['available']);
        self::assertSame(500, $committed['held']);
        self::assertSame(0, $committed['release_movements']);
        self::assertSame('release_pending', $committed['record']->state);
        self::assertSame('pending', $committed['intent']->state);

        // 2. Retry with original key -> commits cleanly once.
        $first = $action->execute($request);
        self::assertFalse($first->replayed);
        self::assertSame(['reservation_id' => self::RESERVATION, 'state' => 'released'], $first->data);
        self::assertSame('released', $committed['hold_state']);
        self::assertSame(100_000, $committed['available']);
        self::assertSame(0, $committed['held']);
        self::assertSame(1, $committed['release_movements']);
        self::assertSame('released', $committed['record']->state);
        self::assertSame('succeeded', $committed['intent']->state);

        // 3. Post-commit lost response replay with original key -> reads same receipt, does not add balance.
        $replay = $action->execute($request);
        self::assertTrue($replay->replayed);
        self::assertSame($first->data, $replay->data);
        self::assertSame(2, $prepareCalls);
        self::assertSame(100_000, $committed['available']);
        self::assertSame(0, $committed['held']);
        self::assertSame(1, $committed['release_movements']);
    }

    public function test_e41_unbounded_model_and_pinned_receipt_prevent_release(): void
    {
        // E4.1/unbounded: model without enforced output bound is rejected before dispatch.
        $catalog = $this->createStub(RateCards::class);
        $catalog->method('active')->willReturn([
            'id' => 'q16c-card-id',
            'snapshot' => new RateCardSnapshot(
                'q16c-rates',
                'central',
                'q16c-key',
                new DateTimeImmutable('2026-07-01T00:00:00Z'),
                new DateTimeImmutable('2026-08-01T00:00:00Z'),
                [new RateCardEntry('provider', 'unbounded-model', textInputMicrosPerMillion: 1_000_000, textOutputMicrosPerMillion: 1_000_000)],
            ),
        ]);
        $quotes = new QuoteCredits(
            $catalog,
            new OutputClampingCalculator(new ModelClamping(), new DualValuationCalculator()),
            new Repository(['controllm' => ['model_limits' => [], 'credits_per_usd' => '100']]),
            $this->createStub(MeteringLedger::class),
        );

        try {
            $quotes->build([
                'provider' => 'provider',
                'model' => 'unbounded-model',
                'prompt_tokens' => 3,
                'max_output_tokens' => 2,
                'max_credits_per_run' => '1000',
            ], (object) ['id' => 'route-1', 'tariffler_pool_id' => 'pool-1', 'monthly_credit_cap' => null]);
            self::fail('Unbounded model must be rejected before dispatch.');
        } catch (UnprovableUpperBoundException) {
            // Expected fail-closed behavior for E4.1/unbounded.
        }

        // Pinned provider receipt prevents release even if caller supplies no_effect_evidence (e.g. after provider fallback).
        $scope = new MeteringScope('019457fe-1bd9-7eff-a2b6-1d3401b7c101', '019457fe-1bd9-7eff-a2b6-1d3401b7c102', 'q16c');
        $record = (object) [
            'id' => '019457fe-1bd9-7eff-a2b6-1d3401b7c399',
            'state' => 'unknown',
            'tariffler_reservation_id' => self::RESERVATION,
            'attempt_key' => 'q16c-attempt-pinned',
            'dispatch_fence' => 2,
            'pinned_receipt_sha256' => hash('sha256', 'already-pinned-provider-receipt'),
        ];
        $ledger = $this->createMock(MeteringLedger::class);
        $ledger->method('record')->willReturn($record);
        $ledger->method('intent')->willReturn(null);
        $ledger->method('transaction')->willReturnCallback(static fn ($s, $a, $d, Closure $w) => $w());
        $credits = $this->createMock(CreditReservations::class);
        $credits->expects($this->never())->method('prepareRelease');

        $action = new ReleaseCreditsAction($ledger, new MeteringReservation($ledger), $credits);
        try {
            $action->execute(new MeteringRequest($scope, hash('sha256', 'pinned-release'), WireDeadlineBudget::start(5_000), [
                'reservation_id' => self::RESERVATION,
                'attempt_key' => 'q16c-attempt-pinned',
                'dispatch_fence' => 2,
                'no_effect_evidence' => hash('sha256', 'late-no-effect'),
            ]));
            self::fail('Reservation with pinned receipt must not be released.');
        } catch (DomainProblem $problem) {
            self::assertSame(409, $problem->httpStatus());
        }
    }
}
