<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AiMetering\Tests\Unit;

use Closure;
use ControLLM\Contracts\Data\RateCardEntry;
use ControLLM\Contracts\Data\RateCardSnapshot;
use ControLLM\Contracts\Math\DualValuationCalculator;
use ControLLM\Contracts\Math\OutputClampingCalculator as ModelClamping;
use DateTimeImmutable;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Wire\Client\WireDeadlineBudget;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexCrm\Modules\AiMetering\Application\Actions\SettleCreditsAction;
use FlexCrm\Modules\AiMetering\Application\Ports\CreditReservations;
use FlexCrm\Modules\AiMetering\Application\Ports\CreditSettlement;
use FlexCrm\Modules\AiMetering\Application\Ports\MeteringLedger;
use FlexCrm\Modules\AiMetering\Application\Ports\RateCards;
use FlexCrm\Modules\AiMetering\Application\Services\MeteringReservation;
use FlexCrm\Modules\AiMetering\Application\Services\QuoteCredits;
use FlexCrm\Modules\AiMetering\Domain\MeteringRequest;
use FlexCrm\Modules\AiMetering\Domain\MeteringScope;
use FlexCrm\Modules\AiMetering\Domain\OutputClampingCalculator;
use FlexCrm\Modules\AiMetering\Domain\Problems\AiMeteringProblems;
use FlexCrm\Modules\AiMetering\Domain\ProviderReceipt;
use Illuminate\Config\Repository;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;

final class SettleTransactionQ16bTest extends TestCase
{
    private const string RESERVATION = '019457fe-1bd9-7eff-a2b6-1d3401b7b401';
    private const string USAGE_DIGEST = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    public function test_pre_commit_abort_after_port_settle_rolls_back_and_post_commit_replay_returns_single_charge(): void
    {
        $scope = new MeteringScope('019457fe-1bd9-7eff-a2b6-1d3401b7b101', '019457fe-1bd9-7eff-a2b6-1d3401b7b102', 'q16b');
        $attempt = 'q16b-attempt-1';
        $receipt = $this->signedReceipt('call-p1', fence: 2, prompt: 2, completion: 2, reasoning: 0);
        $request = $this->settleRequest($scope, $attempt, $receipt['payload'], $receipt['digest'], fence: 2);

        $committed = [
            'record' => (object) [
                'id' => '019457fe-1bd9-7eff-a2b6-1d3401b7b301',
                'account_id' => $scope->account,
                'company_id' => $scope->company,
                'incarnation' => $scope->incarnation,
                'attempt_key' => $attempt,
                'state' => 'dispatching',
                'tariffler_reservation_id' => self::RESERVATION,
                'dispatch_fence' => 2,
                'pinned_receipt_sha256' => null,
                'billable_credits_minor' => null,
                'created_at' => '2026-07-01T00:00:00Z',
            ],
            'intent' => null,
            'settlements' => [],
            'outbox' => [],
        ];
        $working = null;
        $abortAfterSettle = true;

        $plan = (object) [
            'request' => [
                'wire' => [
                    'rate_card_id' => 'q16b-card-id',
                    'provider' => 'provider',
                    'model' => 'model',
                    'credits_per_usd' => '100',
                    'reserved_credits_minor' => '500',
                    'clamped_max_output_tokens' => 4,
                    'clamped_max_reasoning_tokens' => 0,
                    'max_audio_input_ms' => 0,
                    'max_audio_output_ms' => 0,
                ],
                'rate_card_digest' => 'q16b-rate-digest',
                'prompt_tokens' => 3,
                'route_id' => '019457fe-1bd9-7eff-a2b6-1d3401b7b201',
                'monthly_credit_cap' => '400',
            ],
        ];

        $ledger = $this->createMock(MeteringLedger::class);
        $ledger->method('record')->willReturnCallback(static function () use (&$committed, &$working): stdClass {
            $state = $working ?? $committed;

            return clone $state['record'];
        });
        $ledger->method('intent')->willReturnCallback(static function (stdClass $record, string $kind) use ($plan, &$committed, &$working): ?stdClass {
            if ($kind === 'reserve') {
                return $plan;
            }
            if ($kind !== 'capture') {
                return null;
            }
            $state = $working ?? $committed;

            return $state['intent'] === null ? null : clone $state['intent'];
        });
        $ledger->expects($this->once())->method('pinReceipt');
        $ledger->method('prepare')->willReturnCallback(static function (stdClass $record, MeteringRequest $req, string $kind, array $data = [], string $credits = '0') use (&$working): stdClass {
            if ($working['intent'] === null) {
                $working['intent'] = (object) [
                    'id' => '019457fe-1bd9-7eff-a2b6-1d3401b7b302',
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
        $ledger->method('update')->willReturnCallback(static function (stdClass $record, string $state, array $fields = []) use (&$working, &$abortAfterSettle): void {
            if ($state === 'settled' && $abortAfterSettle) {
                $abortAfterSettle = false;
                // Settlement already executed in working tx state; aborting before commit must roll back both.
                self::assertCount(1, $working['settlements']);
                throw new RuntimeException('Simulated abort after port settle before commit.');
            }
            $working['record']->state = $state;
            foreach ($fields as $k => $v) {
                $working['record']->{$k} = $v;
            }
        });
        $ledger->method('publishCreditThresholds')->willReturnCallback(static function (stdClass $record, string $route, string $cap, string $credits) use (&$working): void {
            $working['outbox'][] = ['route' => $route, 'cap' => $cap, 'credits' => $credits];
        });
        $ledger->method('finish')->willReturnCallback(static function (stdClass $intent, array $result, bool $succeeded = true) use (&$working): void {
            $working['intent']->state = $succeeded ? 'succeeded' : 'failed';
            $working['intent']->result = $result;
        });
        $ledger->method('transaction')->willReturnCallback(static function (MeteringScope $s, string $att, ?WireDeadlineBudget $d, Closure $work) use (&$committed, &$working): mixed {
            $working = [
                'record' => clone $committed['record'],
                'intent' => $committed['intent'] === null ? null : clone $committed['intent'],
                'settlements' => $committed['settlements'],
                'outbox' => $committed['outbox'],
            ];
            try {
                $res = $work();
                $committed = $working;

                return $res;
            } finally {
                $working = null;
            }
        });

        $hold = (object) [
            'id' => self::RESERVATION,
            'state' => 'dispatching',
            'dispatch_attempt' => $attempt,
            'fence' => 2,
            'state_version' => 2,
        ];
        $credits = $this->createStub(CreditReservations::class);
        $credits->method('current')->willReturn($hold);

        $settlement = $this->createMock(CreditSettlement::class);
        $settlement->expects($this->exactly(2))->method('prepareCapture')
            ->willReturnCallback(static function (MeteringScope $s, stdClass $row, stdClass $intent, bool $overdraft) use (&$working, $attempt): Closure {
                self::assertNull($working, 'prepareCapture must run outside the client transaction.');
                self::assertSame($attempt, $row->dispatch_attempt);
                self::assertSame('400', $intent->pending_credits_minor);
                self::assertFalse($overdraft);

                return static function () use (&$working, $intent): array {
                    self::assertNotNull($working, 'Prepared settle closure must run inside the client transaction.');
                    $working['settlements'][$intent->external_effect_key] = [
                        'credits' => $intent->pending_credits_minor,
                        'digest' => self::USAGE_DIGEST,
                    ];

                    return $working['settlements'][$intent->external_effect_key];
                };
            });

        $action = new SettleCreditsAction($ledger, new MeteringReservation($ledger), $credits, $settlement, $this->quotes($ledger));

        // 1. Pre-commit abort after port settle -> rolls back BOTH settlement and ledger/outbox.
        try {
            $action->execute($request, overdraft: false);
            self::fail('Expected simulated pre-commit abort.');
        } catch (RuntimeException $e) {
            self::assertSame('Simulated abort after port settle before commit.', $e->getMessage());
        }
        self::assertSame([], $committed['settlements']);
        self::assertSame([], $committed['outbox']);
        self::assertSame('settle_pending', $committed['record']->state);
        self::assertNull($committed['record']->billable_credits_minor);
        self::assertSame('pending', $committed['intent']->state);

        // 2. Retry succeeds and commits atomically (1 settlement, 1 outbox event, settled state).
        $committedResult = $action->execute($request, overdraft: false);
        self::assertFalse($committedResult->replayed);
        self::assertSame('settled', $committedResult->data['state']);
        self::assertSame('400', $committedResult->data['billable_credits_minor']);
        self::assertSame(self::USAGE_DIGEST, $committedResult->data['usage_digest']);
        self::assertCount(1, $committed['settlements']);
        self::assertCount(1, $committed['outbox']);
        self::assertSame('settled', $committed['record']->state);
        self::assertSame('succeeded', $committed['intent']->state);

        // 3. Lost response after commit -> replay returns exact same receipt without second settle or outbox event.
        $replayed = $action->execute($request, overdraft: false);
        self::assertTrue($replayed->replayed);
        self::assertSame($committedResult->data, $replayed->data);
        self::assertCount(1, $committed['settlements']);
        self::assertCount(1, $committed['outbox']);

        // 4. E4.1/fallback: another physical_call_id against the same attempt fails closed with conflict (0 extra charges).
        $fallback = $this->signedReceipt('call-fallback-p2', fence: 2, prompt: 2, completion: 2, reasoning: 0);
        $fallbackRequest = $this->settleRequest($scope, $attempt, $fallback['payload'], $fallback['digest'], fence: 2);
        try {
            $action->execute($fallbackRequest, overdraft: false);
            self::fail('Fallback physical_call_id on the same attempt must fail closed with conflict.');
        } catch (DomainProblem $problem) {
            self::assertSame(AiMeteringProblems::conflict()->errorCode, $problem->errorCode);
        }
        self::assertCount(1, $committed['settlements']);
        self::assertCount(1, $committed['outbox']);
    }

    public function test_unconfirmed_quantity_and_conservative_overrun_clamp(): void
    {
        $scope = new MeteringScope('019457fe-1bd9-7eff-a2b6-1d3401b7b101', '019457fe-1bd9-7eff-a2b6-1d3401b7b102', 'q16b');
        $attempt = 'q16b-unconfirmed';

        // 1. Tampered digest (unconfirmed receipt) rejected before any transaction.
        $receipt = $this->signedReceipt('call-u1', fence: 2, prompt: 2, completion: 2, reasoning: 0);
        $badDigestRequest = $this->settleRequest($scope, $attempt, $receipt['payload'], str_repeat('0', 64), fence: 2);
        $ledger = $this->createMock(MeteringLedger::class);
        $ledger->expects($this->never())->method('transaction');
        $credits = $this->createStub(CreditReservations::class);
        $settlement = $this->createMock(CreditSettlement::class);
        $settlement->expects($this->never())->method('prepareCapture');
        $action = new SettleCreditsAction($ledger, new MeteringReservation($ledger), $credits, $settlement, $this->quotes($ledger));

        try {
            $action->execute($badDigestRequest, overdraft: false);
            self::fail('Tampered receipt digest must be rejected.');
        } catch (InvalidArgumentException) {
            // Expected fail-closed rejection.
        }

        // 2. Negative completion_tokens rejected before any transaction.
        $negative = $this->signedReceipt('call-u2', fence: 2, prompt: 2, completion: -1, reasoning: 0);
        $negativeRequest = $this->settleRequest($scope, $attempt, $negative['payload'], $negative['digest'], fence: 2);
        try {
            $action->execute($negativeRequest, overdraft: false);
            self::fail('Negative token counter must be rejected.');
        } catch (InvalidArgumentException) {
            // Expected fail-closed rejection.
        }

        // 3. Overrun above held ceiling (E4.1/inclusive-cache 600+200=800 -> 80000 vs held 50000) clamps conservatively.
        $overrunReceipt = $this->signedReceipt('call-overrun', fence: 2, prompt: 600, completion: 200, reasoning: 0);
        $overrunRequest = $this->settleRequest($scope, $attempt, $overrunReceipt['payload'], $overrunReceipt['digest'], fence: 2);
        $row = (object) [
            'id' => '019457fe-1bd9-7eff-a2b6-1d3401b7b309',
            'state' => 'dispatching',
            'tariffler_reservation_id' => self::RESERVATION,
            'dispatch_fence' => 2,
            'attempt_key' => $attempt,
        ];
        $plan = (object) [
            'request' => [
                'wire' => [
                    'rate_card_id' => 'q16b-card-id',
                    'provider' => 'provider',
                    'model' => 'model',
                    'credits_per_usd' => '100',
                    'reserved_credits_minor' => '50000',
                    'clamped_max_output_tokens' => 200,
                    'clamped_max_reasoning_tokens' => 0,
                    'max_audio_input_ms' => 0,
                    'max_audio_output_ms' => 0,
                ],
                'rate_card_digest' => 'q16b-rate-digest',
                'prompt_tokens' => 600,
            ],
        ];
        $intent = null;
        $ledger2 = $this->createMock(MeteringLedger::class);
        $ledger2->method('record')->willReturn($row);
        $ledger2->method('intent')->willReturnCallback(static fn ($r, string $k): ?stdClass => $k === 'reserve' ? $plan : ($k === 'capture' ? $intent : null));
        $ledger2->method('transaction')->willReturnCallback(static fn ($s, $a, $d, Closure $w): mixed => $w());
        $ledger2->method('pinReceipt');
        $ledger2->method('update')->willReturnCallback(static function (stdClass $r, string $state): void {
            $r->state = $state;
        });
        $ledger2->method('prepare')->willReturnCallback(static function ($r, $req, $k, array $data = [], string $c = '0') use (&$intent): stdClass {
            return $intent ??= (object) ['state' => 'pending', 'request' => $data, 'pending_credits_minor' => $c, 'external_effect_key' => 'k-overrun'];
        });
        $ledger2->method('finish')->willReturnCallback(static function (stdClass $i, array $res): void {
            $i->state = 'succeeded';
            $i->result = $res;
        });
        $credits2 = $this->createStub(CreditReservations::class);
        $credits2->method('current')->willReturn((object) ['id' => self::RESERVATION, 'state' => 'dispatching']);
        $settlement2 = $this->createMock(CreditSettlement::class);
        $settlement2->expects($this->once())->method('prepareCapture')
            ->willReturnCallback(static function ($s, $h, stdClass $i): Closure {
                self::assertSame('50000', $i->pending_credits_minor);
                self::assertTrue($i->request['conservative']);

                return static fn (): array => ['credits' => '50000', 'digest' => self::USAGE_DIGEST];
            });
        $action2 = new SettleCreditsAction($ledger2, new MeteringReservation($ledger2), $credits2, $settlement2, $this->quotes($ledger2));
        $result = $action2->execute($overrunRequest, overdraft: false);
        self::assertSame('settled_conservative', $result->data['state']);
        self::assertSame('50000', $result->data['billable_credits_minor']);
    }

    /** @return array{payload: stdClass, digest: string} */
    private function signedReceipt(string $callId, int $fence, int $prompt, int $completion, int $reasoning): array
    {
        $payload = (object) [
            'physical_call_id' => $callId,
            'dispatch_fence' => $fence,
            'prompt_tokens' => $prompt,
            'completion_tokens' => $completion,
            'reasoning_tokens' => $reasoning,
        ];
        $canonical = (new JcsCanonicalizer())->canonicalize(json_encode($payload, JSON_THROW_ON_ERROR), true);

        return ['payload' => $payload, 'digest' => hash('sha256', $canonical)];
    }

    private function settleRequest(MeteringScope $scope, string $attempt, stdClass $receipt, string $digest, int $fence): MeteringRequest
    {
        $input = [
            'reservation_id' => self::RESERVATION,
            'attempt_key' => $attempt,
            'dispatch_fence' => $fence,
            'receipt_sha256' => $digest,
            'receipt' => $receipt,
        ];

        return new MeteringRequest(
            $scope,
            hash('sha256', json_encode($input, JSON_THROW_ON_ERROR)),
            WireDeadlineBudget::start(5_000),
            $input,
            'q16b-settle-idem',
        );
    }

    private function quotes(MeteringLedger $ledger): QuoteCredits
    {
        $card = new RateCardSnapshot(
            'q16b-card',
            'central',
            'q16b-key',
            new DateTimeImmutable('-1 hour'),
            new DateTimeImmutable('+1 hour'),
            [new RateCardEntry(
                'provider',
                'model',
                textInputMicrosPerMillion: 1_000_000,
                textOutputMicrosPerMillion: 1_000_000,
                cachedInputMicrosPerMillion: 100_000,
            )],
        );
        $cards = $this->createStub(RateCards::class);
        $cards->method('pinned')->willReturn($card);

        return new QuoteCredits($cards, new OutputClampingCalculator(new ModelClamping(), new DualValuationCalculator()), new Repository(), $ledger);
    }
}
