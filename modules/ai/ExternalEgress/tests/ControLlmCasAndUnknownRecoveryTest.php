<?php

declare(strict_types=1);

namespace FlexCrm\Modules\ExternalEgress\Tests;

use FlexChassis\Wire\Client\WireReceipt;
use FlexChassis\Wire\Jcs\JcsDigest;
use FlexChassis\Wire\Signing\WireContext;
use FlexChassis\Wire\Signing\WireHeaderConfig;
use FlexChassis\Wire\WireResult;
use FlexCrm\Modules\AgentRuntime\Infrastructure\Metering\Actions\ReconcileMeteredDispatchAction;
use FlexCrm\Modules\AgentRuntime\Infrastructure\Metering\ControLlmWireMeteringAdapter;
use FlexCrm\Modules\AgentRuntime\Infrastructure\Metering\DispatchGuardStore;
use FlexCrm\Modules\AgentRuntime\Infrastructure\Metering\DispatchOutcome;
use FlexCrm\Modules\AgentRuntime\Infrastructure\Metering\MeteringWireGateway;
use FlexCrm\Modules\AgentRuntime\Infrastructure\Metering\ReceiptStorage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ControLlmCasAndUnknownRecoveryTest extends TestCase
{
    private const ID = '01940000-0000-7000-8000-000000000001';
    private const EFFECT = 'decaf0decaf0decaf0decaf0decaf0decaf0decaf0decaf0decaf0decaf0abcd';
    private const RESERVATION = ['reservation_id' => self::ID, 'attempt_key' => 'attempt', 'metering_record_id' => self::ID];

    #[DataProvider('denialReplayFlags')]
    public function test_denial_never_attempts_cas_or_provider_io(bool $bodyReplay, bool $wireReplay): void
    {
        $wire = $this->createMock(MeteringWireGateway::class);
        $denial = $this->authorization(false, $bodyReplay);
        $wire->expects(self::once())->method('call')->willReturn($wireReplay
            ? new WireReceipt($denial->operationId, $denial->inputHash, $denial->result->asReplay())
            : $denial);
        $guards = $this->createMock(DispatchGuardStore::class);
        $guards->expects(self::never())->method('acquire');
        $guards->expects(self::once())->method('mark')->with(self::anything(), self::ID, 'attempt', 'denied');
        $receipts = $this->createMock(ReceiptStorage::class);
        $receipts->expects(self::never())->method('persist');
        $service = new ControLlmWireMeteringAdapter($wire, $guards, $receipts);
        try {
            $service->dispatch($this->context(), self::ID, self::RESERVATION, static fn () => self::fail('Paid call on denial.'));
        } catch (DispatchOutcome $failure) {
            self::assertSame(402, $failure->status);
            return;
        }
        self::fail('The denial should stop dispatch.');
    }

    public static function denialReplayFlags(): iterable
    {
        yield 'fresh denial' => [false, false];
        yield 'replayed denial in payload' => [true, false];
        yield 'replayed denial in Wire envelope' => [false, true];
    }

    public function test_fresh_call_and_replayed_retry_send_exactly_once(): void
    {
        $calls = 0;
        $wire = $this->createMock(MeteringWireGateway::class);
        $wire->expects(self::exactly(4))->method('call')->willReturnOnConsecutiveCalls(
            $this->authorization(true, false), $this->reply(['state' => 'settled', 'reservation_id' => self::ID]),
            $this->authorization(true, true), $this->reply(['state' => 'settled']),
        );
        $guards = $this->createMock(DispatchGuardStore::class);
        $guards->expects(self::once())->method('acquire')->willReturn(true);
        $marks = [];
        $guards->expects(self::exactly(2))->method('mark')->willReturnCallback(static function ($ctx, $id, $attempt, $state) use (&$marks): void {
            $marks[] = $state;
        });
        $receipts = $this->createMock(ReceiptStorage::class);
        $receipts->expects(self::once())->method('persist')->willReturn(str_repeat('b', 64));
        $service = new ControLlmWireMeteringAdapter($wire, $guards, $receipts);
        $send = static function (string $effect, array $limits) use (&$calls): array {
            self::assertSame(self::EFFECT, $effect);
            self::assertSame(128, $limits['max_output_tokens']);
            $calls++;
            return ['physical_call_id' => 'provider-job'];
        };
        $service->dispatch($this->context(), self::ID, self::RESERVATION, $send);
        try {
            $service->dispatch($this->context(), self::ID, self::RESERVATION, $send);
            self::fail('The replay should stop dispatch.');
        } catch (DispatchOutcome $failure) {
            self::assertSame('aborted_replayed', $failure->reason);
        }
        self::assertSame(1, $calls);
        self::assertSame(['settled', 'aborted_replayed'], $marks);
    }

    public function test_cas_loss_aborts_even_with_fresh_authorization(): void
    {
        $wire = $this->createMock(MeteringWireGateway::class);
        $wire->expects(self::exactly(2))->method('call')->willReturnOnConsecutiveCalls(
            $this->authorization(true, false), $this->reply(['state' => 'dispatching']),
        );
        $guards = $this->createMock(DispatchGuardStore::class);
        $guards->expects(self::once())->method('acquire')->willReturn(false);
        $guards->expects(self::once())->method('mark')->with(self::anything(), self::ID, 'attempt', 'aborted_replayed');
        $service = new ControLlmWireMeteringAdapter($wire, $guards, $this->createStub(ReceiptStorage::class));
        $this->expectExceptionMessage('aborted_replayed');
        $service->dispatch($this->context(), self::ID, self::RESERVATION, static fn () => self::fail('Paid call after CAS loss.'));
    }

    public function test_tcp_drop_is_reported_then_existing_provider_receipt_is_captured(): void
    {
        $wire = $this->createMock(MeteringWireGateway::class);
        $operations = [];
        $wire->expects(self::exactly(4))->method('call')->willReturnCallback(function ($ctx, $op, $key, $data) use (&$operations): WireReceipt {
            $operations[] = $op;
            if (count($operations) === 2) {
                self::assertTrue($data['report_unknown']);
            }
            if ($op === 'capture-v2') {
                self::assertSame(str_repeat('b', 64), $data['receipt_sha256']);
            }
            return $op === 'authorize-dispatch' ? $this->authorization(true, false)
                : $this->reply(['state' => $op === 'capture-v2' ? 'settled' : 'unknown', 'reservation_id' => self::ID,
                    'attempt_key' => 'attempt', 'dispatch_fence' => 2, 'external_effect_key' => self::EFFECT]);
        });
        $guards = $this->createMock(DispatchGuardStore::class);
        $guards->expects(self::once())->method('acquire')->willReturn(true);
        $marks = [];
        $guards->expects(self::exactly(2))->method('mark')->willReturnCallback(static function ($ctx, $id, $attempt, $state) use (&$marks): void {
            $marks[] = $state;
        });
        $receipts = $this->createMock(ReceiptStorage::class);
        $receipts->expects(self::once())->method('persist')->with(self::EFFECT, ['physical_call_id' => 'provider-job', 'dispatch_fence' => 2])
            ->willReturn(str_repeat('b', 64));
        $service = new ControLlmWireMeteringAdapter($wire, $guards, $receipts);
        try {
            $service->dispatch($this->context(), self::ID, self::RESERVATION, static fn () => throw new RuntimeException('TCP dropped'));
            self::fail('The transport must report the original uncertainty.');
        } catch (RuntimeException $failure) {
            self::assertSame('TCP dropped', $failure->getMessage());
        }
        $reconciler = new ReconcileMeteredDispatchAction($wire, $service, $guards, $receipts);
        $result = $reconciler->execute($this->context(), self::ID, 'attempt', static function ($effect): array {
            self::assertSame(self::EFFECT, $effect);
            return ['physical_call_id' => 'provider-job'];
        });
        self::assertSame('settled', $result['state']);
        self::assertSame(['authorize-dispatch', 'status-v2', 'status-v2', 'capture-v2'], $operations);
        self::assertSame(['unknown', 'settled'], $marks);
    }

    private function authorization(bool $allow, bool $replay): WireReceipt
    {
        return $this->reply(['dispatch_authorized' => $allow, 'replayed' => $replay, 'reservation_id' => self::ID,
            'attempt_key' => 'attempt', 'dispatch_fence' => 2, 'external_effect_key' => self::EFFECT,
            'limits' => (object) ['max_output_tokens' => 128, 'max_reasoning_tokens' => 0, 'max_audio_input_ms' => 0, 'max_audio_output_ms' => 0]]);
    }

    private function reply(array $data): WireReceipt
    {
        return new WireReceipt(self::ID, JcsDigest::ofCanonical('{}'), WireResult::applied((object) $data));
    }

    private function context(): WireContext
    {
        return WireContext::fromClaims([
            'account_id' => self::ID, 'company_id' => self::ID, 'actor_id' => self::ID, 'incarnation' => 'v1',
            'active_role_id' => self::ID, 'active_role_slug' => 'company_owner', 'company_mode' => 'scoped',
            'role_revision' => 1, 'policy_epoch' => 1, 'access_epoch' => 1, 'org_epoch' => 1,
            'issuer_cell' => 'ai', 'audience_cell' => 'central', 'issued_at_unix_ms' => time() * 1000,
            'nonce' => str_repeat('a', 32), 'hop_count' => 0,
        ], new WireHeaderConfig('FlexCrm', 'ai', ['central', 'crm', 'files', 'messenger', 'feed', 'ai'], 'central'));
    }
}
