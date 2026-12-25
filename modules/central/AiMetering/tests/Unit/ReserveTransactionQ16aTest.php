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
use FlexCrm\Modules\AiMetering\Application\Actions\ReserveCreditsAction;
use FlexCrm\Modules\AiMetering\Application\Ports\CreditReservations;
use FlexCrm\Modules\AiMetering\Application\Ports\MeteringLedger;
use FlexCrm\Modules\AiMetering\Application\Ports\RateCards;
use FlexCrm\Modules\AiMetering\Application\Services\QuoteCredits;
use FlexCrm\Modules\AiMetering\Domain\MeteringRequest;
use FlexCrm\Modules\AiMetering\Domain\MeteringScope;
use FlexCrm\Modules\AiMetering\Domain\OutputClampingCalculator;
use FlexCrm\Modules\AiMetering\Domain\Problems\AiMeteringProblems;
use Illuminate\Config\Repository;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;

final class ReserveTransactionQ16aTest extends TestCase
{
    public function test_pre_commit_abort_after_port_hold_rolls_back_and_post_commit_replay_returns_single_hold(): void
    {
        $scope = new MeteringScope('019457fe-1bd9-7eff-a2b6-1d3401b7a101', '019457fe-1bd9-7eff-a2b6-1d3401b7a102', 'q16a');
        $route = (object) [
            'id' => '019457fe-1bd9-7eff-a2b6-1d3401b7a201',
            'tariffler_pool_id' => '019457fe-1bd9-7eff-a2b6-1d3401b7a202',
            'monthly_credit_cap' => '1000000',
            'is_active' => true,
        ];
        $input = [
            'provider' => 'provider',
            'model' => 'model',
            'prompt_tokens' => 600,
            'max_output_tokens' => 200,
            'max_credits_per_run' => '100000',
            'attempt_key' => 'q16a-attempt-1',
        ];
        $request = new MeteringRequest($scope, hash('sha256', json_encode($input, JSON_THROW_ON_ERROR)),
            WireDeadlineBudget::start(5_000), $input, 'q16a-idem-1');

        // Committed state vs uncommitted transaction state (simulates rollback on exception).
        $committed = ['record' => null, 'intent' => null, 'holds' => []];
        $working = null;
        $abortAfterHold = true;

        $ledger = $this->createMock(MeteringLedger::class);
        $ledger->method('route')->willReturn($route);
        $ledger->method('monthlyUsage')->willReturn(['committed' => '0', 'held' => '0']);
        $ledger->method('policy')->willReturn((object) ['overdraft_enabled' => false, 'open_unknown_count' => 0, 'max_unknown_in_flight' => 5]);
        $ledger->method('record')->willReturnCallback(static function () use (&$committed, &$working): ?stdClass {
            $state = $working ?? $committed;

            return $state['record'] === null ? null : clone $state['record'];
        });
        $ledger->method('start')->willReturnCallback(static function (MeteringScope $s, string $attempt) use (&$working): stdClass {
            $working['record'] = (object) [
                'id' => '019457fe-1bd9-7eff-a2b6-1d3401b7a301',
                'account_id' => $s->account,
                'company_id' => $s->company,
                'incarnation' => $s->incarnation,
                'attempt_key' => $attempt,
                'state' => 'reserve_pending',
                'tariffler_reservation_id' => null,
                'dispatch_fence' => 0,
                'created_at' => '2026-07-01T00:00:00Z',
            ];

            return clone $working['record'];
        });
        $ledger->method('prepare')->willReturnCallback(static function (stdClass $record, MeteringRequest $req, string $kind, array $data = [], string $credits = '0') use (&$working): stdClass {
            if ($working['intent'] === null) {
                $working['intent'] = (object) [
                    'id' => '019457fe-1bd9-7eff-a2b6-1d3401b7a302',
                    'metering_record_id' => $record->id,
                    'effect_kind' => $kind,
                    'external_effect_key' => $req->scope->effectKey($record->attempt_key, $kind),
                    'request_sha256' => $req->digest,
                    'pending_credits_minor' => $credits,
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
        $ledger->method('update')->willReturnCallback(static function (stdClass $record, string $state, array $fields = []) use (&$working, &$abortAfterHold): void {
            if ($state === 'reserved' && $abortAfterHold) {
                $abortAfterHold = false;
                throw new RuntimeException('Simulated abort after port hold before commit.');
            }
            $working['record']->state = $state;
            foreach ($fields as $k => $v) {
                $working['record']->{$k} = $v;
            }
        });
        $ledger->method('finish')->willReturnCallback(static function (stdClass $intent, array $result, bool $succeeded = true) use (&$working): void {
            $working['intent']->state = $succeeded ? 'succeeded' : 'failed';
            $working['intent']->result = $result;
        });
        $ledger->method('transaction')->willReturnCallback(static function (MeteringScope $s, string $attempt, ?WireDeadlineBudget $d, Closure $work) use (&$committed, &$working): mixed {
            $working = [
                'record' => $committed['record'] === null ? null : clone $committed['record'],
                'intent' => $committed['intent'] === null ? null : clone $committed['intent'],
                'holds' => $committed['holds'],
            ];
            try {
                $res = $work();
                $committed = $working;

                return $res;
            } finally {
                $working = null;
            }
        });

        $credits = $this->createMock(CreditReservations::class);
        $credits->expects($this->exactly(2))->method('prepareReserve')
            ->willReturnCallback(static function (MeteringScope $s, stdClass $r, string $amount, string $effectKey) use (&$working): Closure {
                return static function (stdClass $policy) use (&$working, $effectKey, $amount): stdClass {
                    self::assertNotNull($working, 'Reserve closure must run inside client transaction.');
                    $working['holds'][$effectKey] = (object) [
                        'id' => '019457fe-1bd9-7eff-a2b6-1d3401b7a401',
                        'state' => 'held',
                        'fence' => 1,
                        'state_version' => 1,
                        'amount' => $amount,
                    ];

                    return $working['holds'][$effectKey];
                };
            });

        $action = new ReserveCreditsAction($ledger, $credits, $this->quotes($ledger));

        // 1. Pre-commit abort after port returns hold -> rolls back BOTH hold and ledger.
        try {
            $action->execute($request);
            self::fail('Expected simulated pre-commit abort.');
        } catch (RuntimeException $e) {
            self::assertSame('Simulated abort after port hold before commit.', $e->getMessage());
        }
        self::assertSame([], $committed['holds']);
        self::assertSame('reserve_pending', $committed['record']->state);
        self::assertNull($committed['record']->tariffler_reservation_id);
        self::assertSame('pending', $committed['intent']->state);

        // 2. Retry succeeds and commits both hold and ledger.
        $committedResult = $action->execute($request);
        self::assertFalse($committedResult->replayed);
        self::assertSame('019457fe-1bd9-7eff-a2b6-1d3401b7a401', $committedResult->data['reservation_id']);
        self::assertCount(1, $committed['holds']);
        self::assertSame('reserved', $committed['record']->state);
        self::assertSame('succeeded', $committed['intent']->state);

        // 3. Lost response after commit -> replay returns exact same receipt without second hold or prepareReserve.
        $replayed = $action->execute($request);
        self::assertTrue($replayed->replayed);
        self::assertSame($committedResult->data, $replayed->data);
        self::assertCount(1, $committed['holds']);

        // 4. E4.1/fallback: re-selecting another provider on the same attempt key fails closed without a new intent.
        $fallbackInput = array_replace($input, ['provider' => 'provider-b', 'model' => 'model-b']);
        $fallbackRequest = new MeteringRequest($scope, hash('sha256', json_encode($fallbackInput, JSON_THROW_ON_ERROR)),
            WireDeadlineBudget::start(5_000), $fallbackInput, 'q16a-idem-1');
        try {
            $action->execute($fallbackRequest);
            self::fail('Provider re-selection on the same attempt key should fail closed with conflict.');
        } catch (DomainProblem $problem) {
            self::assertSame(AiMeteringProblems::conflict()->errorCode, $problem->errorCode);
        }
        self::assertCount(1, $committed['holds']);
    }

    public function test_e41_unbounded_model_rejects_before_reserve_with_zero_holds(): void
    {
        $scope = new MeteringScope('019457fe-1bd9-7eff-a2b6-1d3401b7a101', '019457fe-1bd9-7eff-a2b6-1d3401b7a102', 'q16a');
        $route = (object) [
            'id' => '019457fe-1bd9-7eff-a2b6-1d3401b7a201',
            'tariffler_pool_id' => '019457fe-1bd9-7eff-a2b6-1d3401b7a202',
            'monthly_credit_cap' => null,
            'is_active' => true,
        ];
        $ledger = $this->createMock(MeteringLedger::class);
        $ledger->method('record')->willReturn(null);
        $ledger->method('route')->willReturn($route);
        $ledger->expects($this->never())->method('transaction');

        $credits = $this->createMock(CreditReservations::class);
        $credits->expects($this->never())->method('prepareReserve');

        $quotes = $this->quotes($ledger, supportsMaxOutputTokens: false);
        $action = new ReserveCreditsAction($ledger, $credits, $quotes);
        $input = [
            'provider' => 'provider',
            'model' => 'model',
            'prompt_tokens' => 600,
            'max_output_tokens' => 200,
            'max_credits_per_run' => '100000',
            'attempt_key' => 'q16a-unbounded',
        ];
        $request = new MeteringRequest($scope, hash('sha256', json_encode($input, JSON_THROW_ON_ERROR)),
            WireDeadlineBudget::start(5_000), $input, 'q16a-idem-unbounded');

        $this->expectException(UnprovableUpperBoundException::class);
        $action->execute($request);
    }

    public function test_e41_upper_bound_before_reserve_uses_conservative_prompt_ceiling_with_ceil_rounding(): void
    {
        $ledger = $this->createMock(MeteringLedger::class);
        $quotes = $this->quotes($ledger, supportsMaxOutputTokens: true, cachedInputMicrosPerMillion: 100_000);
        $route = (object) [
            'id' => '019457fe-1bd9-7eff-a2b6-1d3401b7a201',
            'tariffler_pool_id' => '019457fe-1bd9-7eff-a2b6-1d3401b7a202',
            'monthly_credit_cap' => null,
            'is_active' => true,
        ];

        // E4.1/inclusive-cache: 600 input_total (even if 100 may later be cached) + 200 output = 800 physical upper bound.
        // Before provider execution, cache hit is unproven, so upper bound conservatively reserves full 600 prompt + 200 output.
        $plan = $quotes->build([
            'provider' => 'provider',
            'model' => 'model',
            'prompt_tokens' => 600,
            'max_output_tokens' => 200,
            'max_credits_per_run' => '1000000',
        ], $route);

        self::assertSame(200, $plan['wire']['clamped_max_output_tokens']);
        self::assertSame(0, $plan['wire']['clamped_max_reasoning_tokens']);
        // (600 * 1_000_000 / 1_000_000 + 200 * 1_000_000 / 1_000_000) = 800 micros * 100 credits_per_usd = 80000 minor credits.
        self::assertSame('80000', $plan['wire']['reserved_credits_minor']);
    }

    private function quotes(MeteringLedger $ledger, bool $supportsMaxOutputTokens = true, int $cachedInputMicrosPerMillion = 500_000): QuoteCredits
    {
        $card = new RateCardSnapshot(
            'q16a-card',
            'central',
            'q16a-key',
            new DateTimeImmutable('-1 hour'),
            new DateTimeImmutable('+1 hour'),
            [new RateCardEntry(
                'provider',
                'model',
                textInputMicrosPerMillion: 1_000_000,
                textOutputMicrosPerMillion: 1_000_000,
                cachedInputMicrosPerMillion: $cachedInputMicrosPerMillion,
            )],
        );
        $cards = $this->createStub(RateCards::class);
        $cards->method('active')->willReturn(['id' => 'q16a-card-id', 'snapshot' => $card]);
        $config = new Repository([
            'controllm' => [
                'credits_per_usd' => '100',
                'model_limits' => [
                    'provider:model' => [
                        'max_context_tokens' => 4096,
                        'hard_max_output_tokens' => 1024,
                        'supports_max_output_tokens' => $supportsMaxOutputTokens,
                    ],
                ],
            ],
        ]);

        return new QuoteCredits($cards, new OutputClampingCalculator(new ModelClamping(), new DualValuationCalculator()), $config, $ledger);
    }
}
