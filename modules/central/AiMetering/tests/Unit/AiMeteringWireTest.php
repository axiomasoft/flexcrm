<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AiMetering\Tests\Unit;

use Closure;
use ControLLM\Contracts\Math\DualValuationCalculator;
use ControLLM\Contracts\Math\OutputClampingCalculator as ModelClamping;
use FlexChassis\Wire\Client\WireReceipt;
use FlexChassis\Wire\Signing\KeyRingInterface;
use FlexChassis\Wire\Signing\WireContext;
use FlexChassis\Wire\Signing\WireHeaderConfig;
use FlexChassis\Wire\Signing\WireKey;
use FlexChassis\Wire\WireOperation;
use FlexChassis\Wire\WireOutcome;
use FlexChassis\Wire\WireProtocol;
use FlexChassis\Wire\WireResponse;
use FlexCrm\Modules\AiMetering\Application\Actions\AuthorizeDispatchAction;
use FlexCrm\Modules\AiMetering\Application\Actions\PreviewBudgetAction;
use FlexCrm\Modules\AiMetering\Application\Actions\RefundCreditsAction;
use FlexCrm\Modules\AiMetering\Application\Actions\ReleaseCreditsAction;
use FlexCrm\Modules\AiMetering\Application\Actions\RenewReservationAction;
use FlexCrm\Modules\AiMetering\Application\Actions\ReservationStatusAction;
use FlexCrm\Modules\AiMetering\Application\Actions\ReserveCreditsAction;
use FlexCrm\Modules\AiMetering\Application\Actions\SettleCreditsAction;
use FlexCrm\Modules\AiMetering\Application\Ports\CreditReservations;
use FlexCrm\Modules\AiMetering\Application\Ports\CreditSettlement;
use FlexCrm\Modules\AiMetering\Application\Ports\MeteringLedger;
use FlexCrm\Modules\AiMetering\Application\Ports\RateCards;
use FlexCrm\Modules\AiMetering\Application\Ports\WireNonceStore;
use FlexCrm\Modules\AiMetering\Application\Services\AiMeteringOperations;
use FlexCrm\Modules\AiMetering\Application\Services\MeteringReservation;
use FlexCrm\Modules\AiMetering\Application\Services\QuoteCredits;
use FlexCrm\Modules\AiMetering\Application\Services\SynchronizeReservation;
use FlexCrm\Modules\AiMetering\Domain\OutputClampingCalculator;
use FlexCrm\Modules\AiMetering\Presentation\Wire\AiMeteringWireController;
use Illuminate\Config\Repository;
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use stdClass;

final class AiMeteringWireTest extends TestCase
{
    private const string RESERVATION = '019457fe-1bd9-7eff-a2b6-1d3401b7a492';
    private const string ACCOUNT = '019457fe-1bd9-7eff-a2b6-1d3401b7a493';
    private const string COMPANY = '019457fe-1bd9-7eff-a2b6-1d3401b7a494';

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_signed_dispatch_is_fresh_once_even_if_a_concurrent_replay_finalizes_first(bool $replayFinalizesFirst): void
    {
        $record = (object) ['state' => 'reserved', 'tariffler_reservation_id' => self::RESERVATION, 'attempt_key' => 'attempt-1',
            'dispatch_fence' => 1];
        $hold = (object) ['state' => 'held', 'state_version' => 1, 'fence' => 1, 'dispatch_attempt' => null,
            'lease_until' => '+2 minutes'];
        $plan = (object) ['request' => [
            'valid_until' => '2099-01-01T00:00:00Z',
            'route_id' => 'route', 'pool_id' => 'pool',
            'wire' => ['clamped_max_output_tokens' => 10, 'clamped_max_reasoning_tokens' => 2, 'max_audio_input_ms' => 0, 'max_audio_output_ms' => 0],
        ]];
        $intent = null;
        $inTransaction = false;
        $ledger = $this->createStub(MeteringLedger::class);
        $ledger->method('record')->willReturn($record);
        $ledger->method('route')->willReturn((object) ['id' => 'route', 'tariffler_pool_id' => 'pool']);
        $ledger->method('policy')->willReturn((object) ['open_unknown_count' => 0, 'max_unknown_in_flight' => 5]);
        $ledger->method('transaction')->willReturnCallback(static function ($scope, $attempt, $deadline, Closure $action) use (&$inTransaction): mixed {
            self::assertFalse($inTransaction);
            $inTransaction = true;
            try {
                return $action();
            } finally {
                $inTransaction = false;
            }
        });
        $ledger->method('intent')->willReturnCallback(static function ($record, string $kind) use (&$intent, $plan): ?stdClass {
            return $kind === 'reserve' ? $plan : $intent;
        });
        $ledger->method('prepare')->willReturnCallback(static function ($record, $request, $kind, array $data = []) use (&$intent, &$inTransaction): stdClass {
            self::assertTrue($inTransaction);

            return $intent ??= (object) ['state' => 'pending', 'request' => $data, 'external_effect_key' => str_repeat('b', 64)];
        });
        $ledger->method('finish')->willReturnCallback(static function ($row, array $result) use (&$inTransaction): void {
            self::assertTrue($inTransaction);
            $row->state = 'succeeded';
            $row->result = $result;
        });
        $ledger->method('update')->willReturnCallback(static function ($row, string $state, array $fields = []): void {
            $row->state = $state;
            $row->dispatch_fence = $fields['dispatch_fence'] ?? $row->dispatch_fence;
        });
        $credits = $this->createMock(CreditReservations::class);
        $credits->method('current')->willReturn($hold);
        $credits->method('dispatchPermitted')->willReturn(true);
        $input = ['reservation_id' => self::RESERVATION, 'attempt_key' => 'attempt-1'];
        $controller = $this->controller($ledger, $credits);
        $credits->expects($this->exactly($replayFinalizesFirst ? 2 : 1))->method('authorize')->willReturnCallback(function ($scope, $id, $attempt, $version, $fence, $key)
            use ($hold, &$intent, &$inTransaction, $replayFinalizesFirst, $controller, $input): bool {
            self::assertFalse($inTransaction);
            self::assertSame('pending', $intent->state);
            self::assertSame([self::RESERVATION, 'attempt-1', 1, 1], [$id, $attempt, $version, $fence]);
            self::assertNotSame($attempt, $key);
            if ($hold->state === 'dispatching') {
                return false;
            }
            $hold->state = 'dispatching';
            $hold->state_version = $hold->fence = 2;
            $hold->dispatch_attempt = $attempt;
            if ($replayFinalizesFirst) {
                $replay = $this->send($controller, 'ai', 'authorize-dispatch', $input);
                self::assertTrue($replay->result->data->dispatch_authorized);
                self::assertTrue($replay->replayed);
                self::assertSame('succeeded', $intent->state);
            }

            return true;
        });
        $first = $this->send($controller, 'ai', 'authorize-dispatch', $input);
        self::assertSame(WireOutcome::Applied, $first->result->outcome);
        self::assertTrue($first->result->data->dispatch_authorized);
        self::assertFalse($first->replayed);
        self::assertSame(2, $first->result->data->dispatch_fence);

        $retry = $this->send($controller, 'ai', 'authorize-dispatch', $input);
        self::assertTrue($retry->replayed);
        self::assertTrue($retry->result->data->replayed);

        $status = $this->send($controller, 'ai', 'status-v2', $input + ['report_unknown' => true, 'dispatch_fence' => 2]);
        self::assertSame('unknown', $status->result->data->state);
        self::assertSame('dispatching', $status->result->data->reservation_state);
    }

    public function test_valid_wire_signature_from_another_cell_cannot_authorize_dispatch(): void
    {
        $ledger = $this->createMock(MeteringLedger::class);
        $ledger->expects($this->never())->method('assertBinding');
        $credits = $this->createMock(CreditReservations::class);
        $credits->expects($this->never())->method('authorize');
        $result = $this->send($this->controller($ledger, $credits), 'comms', 'authorize-dispatch',
            ['reservation_id' => self::RESERVATION, 'attempt_key' => 'attempt-1']);

        self::assertSame(403, $result->result->status);
        self::assertSame('forbidden_issuer', $result->result->problem->error_code);
    }

    public function test_fresh_denial_creates_no_dispatch_intent_or_upstream_authorization(): void
    {
        $ledger = $this->createMock(MeteringLedger::class);
        $ledger->method('record')->willReturn((object) [
            'state' => 'reserved', 'tariffler_reservation_id' => self::RESERVATION, 'attempt_key' => 'attempt-denied',
        ]);
        $ledger->method('transaction')->willReturnCallback(static fn ($scope, $attempt, $deadline, Closure $run): mixed => $run());
        $ledger->method('intent')->willReturnCallback(static fn ($row, $kind): ?stdClass => $kind === 'reserve'
            ? (object) ['request' => ['route_id' => 'route', 'pool_id' => 'pool', 'valid_until' => '2099-01-01T00:00:00Z']] : null);
        $ledger->method('route')->willReturn((object) ['id' => 'route', 'tariffler_pool_id' => 'pool']);
        $ledger->method('policy')->willReturn((object) ['open_unknown_count' => 5, 'max_unknown_in_flight' => 5]);
        $ledger->expects($this->never())->method('prepare');
        $credits = $this->createMock(CreditReservations::class);
        $credits->method('current')->willReturn((object) ['state' => 'held']);
        $credits->expects($this->never())->method('authorize');

        $denied = $this->send($this->controller($ledger, $credits), 'ai', 'authorize-dispatch',
            ['reservation_id' => self::RESERVATION, 'attempt_key' => 'attempt-denied']);
        self::assertSame(WireOutcome::Applied, $denied->result->outcome);
        self::assertFalse($denied->result->data->dispatch_authorized);
        self::assertFalse($denied->result->data->replayed);
    }

    private function controller(MeteringLedger $ledger, CreditReservations $credits): AiMeteringWireController
    {
        $settlement = $this->createStub(CreditSettlement::class);
        $quotes = new QuoteCredits($this->createStub(RateCards::class),
            new OutputClampingCalculator(new ModelClamping(), new DualValuationCalculator()), new Repository(), $ledger);
        $reservation = new MeteringReservation($ledger);
        $nonces = $this->createStub(WireNonceStore::class);
        $nonces->method('claim')->willReturn(true);

        return new AiMeteringWireController($this->protocol('central'), new AiMeteringOperations(
            new PreviewBudgetAction($ledger, $credits, $quotes),
            new ReserveCreditsAction($ledger, $credits, $quotes),
            new AuthorizeDispatchAction($ledger, $reservation, $credits),
            new SettleCreditsAction($ledger, $reservation, $credits, $settlement, $quotes),
            new ReleaseCreditsAction($ledger, $reservation, $credits),
            new RefundCreditsAction($ledger, $reservation, $credits, $settlement, $quotes),
            new RenewReservationAction($ledger, $reservation, $credits),
            new ReservationStatusAction($ledger, $reservation, $credits, new SynchronizeReservation($ledger)),
        ), $ledger, $nonces, new NullLogger());
    }

    private function send(AiMeteringWireController $controller, string $issuer, string $route, array $input): WireReceipt
    {
        $path = AiMeteringWireController::PREFIX.$route;
        $headers = new WireHeaderConfig('FlexCrm', $issuer, ['central', 'crm', 'files', 'messenger', 'feed', 'ai'], 'central');
        $protocol = $this->protocol($issuer);
        $scope = WireContext::fromClaims([
            'account_id' => self::ACCOUNT, 'incarnation' => 'incarnation-1', 'company_id' => self::COMPANY, 'company_mode' => 'scoped',
            'actor_id' => self::COMPANY, 'active_role_id' => self::COMPANY, 'active_role_slug' => 'owner', 'role_revision' => 1,
            'policy_epoch' => 1, 'access_epoch' => 1, 'org_epoch' => 1, 'issuer_cell' => $issuer, 'audience_cell' => 'central',
            'issued_at_unix_ms' => 1, 'nonce' => str_repeat('1', 32), 'hop_count' => 0,
        ], $headers);
        $wire = $protocol->request(new WireOperation('cp.ai_metering.'.str_replace('-', '_', $route), 'POST', $path), $scope,
            self::RESERVATION, 'test-'.$route, json_encode($input, JSON_THROW_ON_ERROR), 5_000,
            '00-11111111111111111111111111111111-2222222222222222-01');
        $request = Request::create($path, 'POST', content: $wire->body);
        $request->headers->add($wire->headers);
        $response = $controller($request);

        return $protocol->verifyResponse($wire, 'central', new WireResponse($response->getStatusCode(),
            $response->headers->all(), (string) $response->getContent()));
    }

    private function protocol(string $cell): WireProtocol
    {
        return new WireProtocol(new WireHeaderConfig('FlexCrm', $cell, ['central', 'crm', 'files', 'messenger', 'feed', 'ai'], 'central'), new class implements KeyRingInterface {
            public function signingKey(string $issuerCell): WireKey
            {
                return new WireKey('test-'.$issuerCell, hash('sha256', 'test-'.$issuerCell, true));
            }

            public function verificationKey(string $issuerCell, string $kid): ?WireKey
            {
                return $kid === 'test-'.$issuerCell ? $this->signingKey($issuerCell) : null;
            }
        });
    }
}
