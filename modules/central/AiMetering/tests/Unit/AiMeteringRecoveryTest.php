<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AiMetering\Tests\Unit;

use Closure;
use ControLLM\Contracts\Data\RateCardEntry;
use ControLLM\Contracts\Data\RateCardSnapshot;
use ControLLM\Contracts\Math\DualValuationCalculator;
use ControLLM\Contracts\Math\OutputClampingCalculator as ModelClamping;
use DateTimeImmutable;
use FlexChassis\Wire\Client\WireDeadlineBudget;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexCrm\Modules\AiMetering\Application\Actions\RenewReservationAction;
use FlexCrm\Modules\AiMetering\Application\Actions\SettleCreditsAction;
use FlexCrm\Modules\AiMetering\Application\Ports\CreditReservations;
use FlexCrm\Modules\AiMetering\Application\Ports\CreditSettlement;
use FlexCrm\Modules\AiMetering\Application\Ports\MeteringLedger;
use FlexCrm\Modules\AiMetering\Application\Ports\RateCards;
use FlexCrm\Modules\AiMetering\Application\Services\MeteringReservation;
use FlexCrm\Modules\AiMetering\Application\Services\QuoteCredits;
use FlexCrm\Modules\AiMetering\Application\Services\SynchronizeReservation;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\AiMetering\Domain\Problems\AiMeteringProblems;
use FlexCrm\Modules\AiMetering\Domain\MeteringRequest;
use FlexCrm\Modules\AiMetering\Domain\MeteringScope;
use FlexCrm\Modules\AiMetering\Domain\OutputClampingCalculator;
use FlexCrm\Modules\AiMetering\Domain\ProviderReceipt;
use FlexCrm\Modules\AiMetering\Infrastructure\Repositories\PostgresMeteringLedger;
use Illuminate\Config\Repository;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use stdClass;

final class AiMeteringRecoveryTest extends TestCase
{
    #[TestWith([false])]
    #[TestWith([true])]
    public function test_unknown_capture_pins_receipt_before_quota_commit_and_replays(bool $tryOverdraftFirst): void
    {
        $scope = new MeteringScope('account', 'company', 'incarnation');
        $reservationId = '019457fe-1bd9-7eff-a2b6-1d3401b7a495';
        $row = (object) ['state' => 'unknown', 'tariffler_reservation_id' => $reservationId, 'dispatch_fence' => 3];
        $hold = (object) ['state' => 'pending_reconciliation'];
        $receipt = (object) [
            'physical_call_id' => 'call-42', 'dispatch_fence' => 3, 'prompt_tokens' => 1,
            'completion_tokens' => 1, 'reasoning_tokens' => 0,
        ];
        $digest = hash('sha256', (new JcsCanonicalizer())->canonicalize(json_encode($receipt, JSON_THROW_ON_ERROR), true));
        $request = new MeteringRequest($scope, 'request-digest', WireDeadlineBudget::start(5_000), [
            'reservation_id' => $reservationId, 'attempt_key' => 'attempt-42', 'dispatch_fence' => 3,
            'receipt_sha256' => $digest, 'receipt' => $receipt,
        ]);
        $ledger = $this->createMock(MeteringLedger::class);
        $ledger->method('record')->willReturn($row);
        $ledger->method('policy')->willReturn((object) ['overdraft_enabled' => true]);
        $plan = (object) ['request' => [
            'wire' => ['rate_card_id' => 'rate-id', 'provider' => 'provider', 'model' => 'model', 'credits_per_usd' => '100',
                'reserved_credits_minor' => '500', 'clamped_max_output_tokens' => 4, 'clamped_max_reasoning_tokens' => 0,
                'max_audio_input_ms' => 0, 'max_audio_output_ms' => 0],
            'rate_card_digest' => 'rate-digest', 'prompt_tokens' => 1,
        ]];
        $catalog = $this->createStub(RateCards::class);
        $catalog->method('pinned')->willReturn(new RateCardSnapshot('rates', 'central', 'keys',
            new DateTimeImmutable('2026-07-01T00:00:00Z'), new DateTimeImmutable('2026-08-01T00:00:00Z'),
            [new RateCardEntry('provider', 'model', textInputMicrosPerMillion: 1_000_000, textOutputMicrosPerMillion: 1_000_000)]));
        $intent = null;
        $inTransaction = false;
        $ledger->method('intent')->willReturnCallback(static function ($record, $kind) use ($plan, &$intent): ?stdClass {
            return $kind === 'reserve' ? $plan : $intent;
        });
        $ledger->method('transaction')->willReturnCallback(static function ($scope, $attempt, $deadline, Closure $execute) use (&$inTransaction): mixed {
            $inTransaction = true;
            try {
                return $execute();
            } finally {
                $inTransaction = false;
            }
        });
        $ledger->expects($this->once())->method('pinReceipt')->willReturnCallback(static function ($record, ProviderReceipt $received) use ($digest): void {
            self::assertSame($digest, $received->digest);
        });
        $ledger->method('update')->willReturnCallback(static function ($record, $state, $fields): void {
            $record->state = $state;
            $record->pinned_receipt_sha256 = $fields['pinned_receipt_sha256'] ?? $record->pinned_receipt_sha256;
        });
        $ledger->method('prepare')->willReturnCallback(static function ($record, $request, $kind, $data, $credits = '0') use (&$intent): stdClass {
            return $intent ??= (object) ['state' => 'pending', 'request' => $data, 'pending_credits_minor' => $credits];
        });
        $ledger->method('finish')->willReturnCallback(static function ($row, $result): void {
            $row->state = 'succeeded';
            $row->result = $result;
        });
        $credits = $this->createStub(CreditReservations::class);
        $credits->method('current')->willReturn($hold);
        $settlement = $this->createMock(CreditSettlement::class);
        $settlement->expects($this->exactly((int) $tryOverdraftFirst))->method('assertOverdraftEligible')
            ->willThrowException(AiMeteringProblems::exhausted());
        $settlement->expects($this->once())->method('prepareCapture')->willReturnCallback(static function ($scope, $hold, $intent) use (
            $row, $digest, &$inTransaction,
        ): Closure {
            self::assertFalse($inTransaction);
            self::assertSame('settle_pending', $row->state);
            self::assertSame($digest, $row->pinned_receipt_sha256);
            self::assertSame('200', $intent->pending_credits_minor);

            return static function () use (&$inTransaction): array {
                self::assertTrue($inTransaction);

                return ['credits' => '200', 'digest' => str_repeat('a', 64)];
            };
        });
        $quotes = new QuoteCredits($catalog, new OutputClampingCalculator(new ModelClamping(), new DualValuationCalculator()), new Repository(), $ledger);
        $capture = new SettleCreditsAction($ledger, new MeteringReservation($ledger), $credits, $settlement, $quotes);

        if ($tryOverdraftFirst) {
            $overdraftReceipt = (object) ((array) $receipt + ['overdraft' => true]);
            $overdraftDigest = hash('sha256', (new JcsCanonicalizer())->canonicalize(json_encode($overdraftReceipt, JSON_THROW_ON_ERROR), true));
            $overdraft = new MeteringRequest($scope, 'overdraft-digest', $request->deadline, array_replace($request->input, [
                'receipt_sha256' => $overdraftDigest, 'receipt' => $overdraftReceipt,
            ]));
            try {
                $capture->execute($overdraft, overdraft: true);
                self::fail('The grant-funded hold accepted overdraft.');
            } catch (DomainProblem $problem) {
                self::assertSame(402, $problem->httpStatus());
            }
            self::assertNull($intent);
            self::assertSame('unknown', $row->state);
            self::assertObjectNotHasProperty('pinned_receipt_sha256', $row);
        }

        $first = $capture->execute($request, overdraft: false);
        $replay = $capture->execute($request, overdraft: false);
        self::assertSame('settled', $first->data['state']);
        self::assertSame('200', $first->data['billable_credits_minor']);
        self::assertSame($first->data, $replay->data);
        self::assertTrue($replay->replayed);
    }

    public function test_in_flight_reserve_counts_as_held_monthly_usage(): void
    {
        $sql = PostgresMeteringLedger::monthlyUsageSql();
        self::assertSame(1, preg_match('/m\.state IN \(([^)]+)\) THEN r\.pending_credits_minor/', $sql, $held));
        $states = array_map(static fn (string $state): string => trim($state, " '"), explode(',', $held[1]));

        self::assertContains('reserve_pending', $states);
        self::assertNotContains('reserve_denied', $states);
        self::assertNotContains('released', $states);
        self::assertNotContains('platform_absorbed', $states);
        self::assertSame(1, preg_match("/m\\.state IN \\('settled', 'settled_conservative', 'reconciled_overdraft'\\)/", $sql));
    }

    public function test_sweep_preserves_uncertain_dispatch_and_releases_only_expired_holds(): void
    {
        $ledger = $this->createMock(MeteringLedger::class);
        $ledger->method('intent')->willReturn((object) ['external_effect_key' => str_repeat('f', 64), 'request' => ['fence' => 2]]);
        $transitions = [];
        $ledger->expects($this->exactly(5))->method('update')->willReturnCallback(static function ($row, $state) use (&$transitions): void {
            $transitions[] = [$row->state, $state];
        });
        $sync = new SynchronizeReservation($ledger);

        self::assertSame('released', $sync->execute((object) ['state' => 'reserved'], (object) ['state' => 'expired'])->state);
        self::assertSame('unknown', $sync->execute((object) ['state' => 'dispatching'], (object) ['state' => 'pending_reconciliation'])->state);
        $recovered = $sync->execute((object) ['state' => 'reserved', 'attempt_key' => 'attempt-42'],
            (object) ['state' => 'pending_reconciliation', 'dispatch_attempt' => 'attempt-42']);
        self::assertSame('unknown', $recovered->state);
        self::assertSame(3, $recovered->dispatch_fence);
        self::assertSame([
            ['reserved', 'release_pending'], ['release_pending', 'released'], ['dispatching', 'unknown'],
            ['reserved', 'dispatching'], ['dispatching', 'unknown'],
        ], $transitions);
    }

    public function test_pending_renewal_uses_its_original_quota_result_after_a_later_renewal(): void
    {
        $scope = new MeteringScope('account', 'company', 'incarnation');
        $id = '019457fe-1bd9-7eff-a2b6-1d3401b7a495';
        $request = new MeteringRequest($scope, 'request-digest', WireDeadlineBudget::start(5_000), [
            'attempt_key' => 'attempt-42', 'reservation_id' => $id, 'lease_until' => '2099-01-01T00:00:01Z',
        ], 'renew-a');
        $intent = (object) [
            'state' => 'pending', 'external_effect_key' => 'original-effect-key',
            'request' => ['dispatch_fence' => 2, 'state_version' => 3, 'lease_until' => '2099-01-01T00:00:00.000+00:00'],
        ];
        $ledger = $this->createMock(MeteringLedger::class);
        $ledger->method('record')->willReturn((object) ['state' => 'reserved', 'tariffler_reservation_id' => $id]);
        $ledger->expects($this->exactly(2))->method('intent')->with(self::isInstanceOf(stdClass::class), 'renew', $request)->willReturn($intent);
        $ledger->expects($this->exactly(3))->method('prepare')->with(self::isInstanceOf(stdClass::class), $request, 'renew')->willReturn($intent);
        $ledger->method('transaction')->willReturnCallback(static fn ($scope, $attempt, $deadline, Closure $run): mixed => $run());
        $ledger->expects($this->once())->method('finish')->willReturnCallback(static function ($row, array $data): void {
            $row->state = 'succeeded';
            $row->result = $data;
        });
        $credits = $this->createMock(CreditReservations::class);
        $credits->expects($this->never())->method('current');
        $original = ['dispatch_fence' => 3, 'state_version' => 4, 'lease_until' => '2099-01-01T00:00:01.000+00:00'];
        $credits->expects($this->once())->method('renew')->with($scope, $id, 3, 2, $request->lease(), 'original-effect-key')
            ->willReturn($original);
        $action = new RenewReservationAction($ledger, new MeteringReservation($ledger), $credits);

        $recovered = $action->execute($request);
        self::assertSame(['accepted' => true, 'reservation_id' => $id] + $original, $recovered->data);
        $replay = $action->execute($request);
        self::assertTrue($replay->replayed);
        self::assertSame($recovered->data, $replay->data);
    }
}
