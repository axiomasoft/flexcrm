<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AiMetering\Tests\Unit;

use DateTimeImmutable;
use DateTimeZone;
use Flex\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\AiMetering\Application\Services\ControLlmMeteringService;
use FlexCrm\Modules\AiMetering\Infrastructure\ControLLM\FlexCrmControLlmAdapter;
use FlexCrm\Modules\AiMetering\Infrastructure\Wire\ControLlmWireMeteringAdapter;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for `ControLlmMeteringService`, `FlexCrmControLlmAdapter`, and `ControLlmWireMeteringAdapter`
 * (`E6.5` §5 #4, `ADR-N22`, `ADR-N33`).
 */
final class ControLlmMeteringServiceTest extends TestCase
{
    public function testGrantPackCreditsTwoPhaseReserveSettleAndReserveRelease(): void
    {
        $adapter = new FlexCrmControLlmAdapter();
        $clockNow = new DateTimeImmutable('2026-12-03T15:00:00Z', new DateTimeZone('UTC'));
        $service = new ControLlmMeteringService($adapter, static fn (): DateTimeImmutable => $clockNow);
        $wire = new ControLlmWireMeteringAdapter($service);

        $accountId = '01940000-0000-7000-8000-000000000501';
        $invoiceId = '01940000-0000-7000-8000-000000000601';

        // 1. Grant 2 packs of `pack:ai_credits_1m` -> 2,000,000 minor credits (idempotent on same operationId)
        $afterGrant = $service->grantPackCredits($accountId, 2, 'op-pack-grant-1', $invoiceId);
        self::assertSame(2_000_000, $afterGrant['granted_minor']);
        self::assertSame(2_000_000, $afterGrant['available_minor']);

        $replayedGrant = $service->grantPackCredits($accountId, 2, 'op-pack-grant-1', $invoiceId);
        $sameInvoice = $service->grantPackCredits($accountId, 2, 'another-operation', $invoiceId);
        self::assertSame($afterGrant['granted_minor'], $sameInvoice['granted_minor']);
        self::assertSame(2_000_000, $replayedGrant['granted_minor']);

        // 2. Two-phase `reserve -> settle` (`reserve_v2` -> `capture_v2`): reserve 500,000, capture 320,000 -> unused 180,000 returned
        $reservation1 = $wire->reserveV2($accountId, 'op-llm-1', 'gemini-4-carbon', 500_000);
        self::assertSame('reserved', $reservation1['state']);
        self::assertSame(1_500_000, $service->getBalance($accountId)['available_minor']);

        $settled1 = $wire->captureV2(
            accountId: $accountId,
            reservationId: (string) $reservation1['id'],
            operationId: 'op-llm-1',
            capturedCreditsMinor: 320_000,
            inputTokens: 12000,
            outputTokens: 4500,
        );
        self::assertSame('captured', $settled1['state']);
        self::assertSame(320_000, $settled1['captured_minor']);

        $balanceAfterSettle = $service->getBalance($accountId);
        self::assertSame(0, $balanceAfterSettle['reserved_minor']);
        self::assertSame(320_000, $balanceAfterSettle['captured_minor']);
        self::assertSame(1_680_000, $balanceAfterSettle['available_minor']);

        // 3. Two-phase `reserve -> release` (`reserve_v2` -> `release_v2`): reserve 400,000, release -> 100% restored
        $reservation2 = $wire->reserveV2($accountId, 'op-llm-2', 'gpt-6.2-astra', 400_000);
        self::assertSame(1_280_000, $service->getBalance($accountId)['available_minor']);

        $released2 = $wire->releaseV2($accountId, (string) $reservation2['id'], 'op-llm-2', 'upstream_timeout_no_effect');
        self::assertSame('released', $released2['state']);
        self::assertSame(1_680_000, $service->getBalance($accountId)['available_minor']);

        // 4. Pre-refund unconsumed balance check: 1 pack (1,000,000) is refundable, 2 packs (2,000,000) is not
        self::assertTrue($wire->verifyRefundableCredits($accountId, 1_000_000));
        self::assertFalse($wire->verifyRefundableCredits($accountId, 2_000_000));
    }

    public function testReserveInsufficientBalanceThrows402InsufficientCreditsDomainProblem(): void
    {
        $adapter = new FlexCrmControLlmAdapter();
        $service = new ControLlmMeteringService($adapter);

        $accountId = '01940000-0000-7000-8000-000000000502';
        $unused = $service->grantPackCredits($accountId, 1, 'op-pack-grant-small', '01940000-0000-7000-8000-000000000602');
        unset($unused);

        try {
            $unusedRes = $service->reserve($accountId, 'op-over-budget', 'gemini-4-carbon', 1_000_001);
            unset($unusedRes);
            self::fail('Expected 402 ai_metering.insufficient_credits DomainProblem was not thrown.');
        } catch (DomainProblem $problem) {
            self::assertSame('ai_metering.insufficient_credits', $problem->errorCode);
            self::assertSame(402, $problem->httpStatus());
        }
    }
}
