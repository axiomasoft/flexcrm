<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SaasBilling\Tests\Unit;

use Billium\Core\Contracts\Runner\OperationRunner;
use Billium\Core\Contracts\Runtime\CallerContext;
use Billium\Core\Data\Runner\OperationSpec;
use Billium\Core\Data\Runner\Receipt;
use Billium\Core\Data\Runner\StoredOutcome;
use Billium\Core\Data\Runtime\Caller;
use Billium\Core\Enums\Modules\ModuleOperationClass;
use Billium\Core\Enums\Runtime\FinancialMode;
use FlexCrm\Modules\SaasBilling\Application\ExecuteBillingOperationHandler;
use FlexCrm\Modules\SaasBilling\Application\VerifyAdmissionTokenHandler;
use FlexCrm\Modules\SaasBilling\Contracts\FinancialAdmissionPort;
use FlexCrm\Modules\SaasBilling\Contracts\RlsContextScopePort;
use FlexCrm\Modules\SaasBilling\Domain\BillingAdmissionDeniedException;
use FlexCrm\Modules\SaasBilling\Domain\FinancialAdmissionGuard;
use FlexCrm\Modules\SaasBilling\Infrastructure\BilliumOperationRunnerAdapter;
use FlexCrm\Modules\SaasBilling\Infrastructure\FileSecretsAdmissionTokenProvider;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use LogicException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

final class BilliumOperationRunnerTest extends TestCase
{
    private const array CURRENT = [
        'installationRef' => 'installation-a',
        'ownerSessionRef' => 'owner-a',
        'deploymentGeneration' => 4,
        'attachmentGeneration' => 7,
        'authorityEpoch' => 15,
    ];

    public function test_nested_transaction_never_resolves_the_runner(): void
    {
        $runner = $this->createMock(OperationRunner::class);
        $runner->expects($this->never())->method('run');
        $this->expectException(LogicException::class);

        $handler = $this->handler($runner, $this->session(), 1);
        $handler->handle($this->operation(), static fn () => throw new LogicException('Unexpected operation body.'));
    }

    public function test_admitted_claims_are_available_only_during_the_vendor_root(): void
    {
        $session = $this->session();
        $runner = $this->createMock(OperationRunner::class);
        $spec = $this->operation();
        $receipt = $this->createStub(Receipt::class);
        $receipt->method('receiptClass')->willReturn('billing.test_recorded');
        $outcome = StoredOutcome::accepted($receipt);
        $runner->expects($this->once())->method('run')->with($spec)->willReturnCallback(
            static function () use ($session, $outcome): StoredOutcome {
                self::assertSame(15, $session->currentToken('installation-a')?->authorityEpoch);
                self::assertNull($session->currentToken('foreign-installation'));

                return $outcome;
            },
        );

        $handler = $this->handler($runner, $session);
        self::assertSame($outcome, $handler->handle($spec, static fn () => $receipt));
        self::assertNull($session->currentToken('installation-a'));
    }

    public function test_vendor_failure_clears_admission(): void
    {
        $session = $this->session();
        $runner = $this->createMock(OperationRunner::class);
        $runner->expects($this->once())->method('run')->willThrowException(new LogicException('Vendor refused'));
        $this->expectExceptionMessage('Vendor refused');

        try {
            $this->handler($runner, $session)->handle($this->operation(), static fn () => null);
        } finally {
            self::assertNull($session->currentToken('installation-a'));
        }
    }

    public function test_stale_token_never_reaches_the_runner(): void
    {
        $runner = $this->createMock(OperationRunner::class);
        $runner->expects($this->never())->method('run');
        $this->expectException(BillingAdmissionDeniedException::class);

        $this->handler($runner, $this->session(), stale: true)
            ->handle($this->operation(), static fn () => null);
    }

    private function operation(): OperationSpec
    {
        return new OperationSpec('billing.record', 'seller-a', 'test', FinancialMode::Active, ModuleOperationClass::NewIntent, ['ledger']);
    }

    private function session(): FileSecretsAdmissionTokenProvider
    {
        return new FileSecretsAdmissionTokenProvider(
            $this->createStub(DatabaseManager::class),
            $this->createStub(RlsContextScopePort::class),
        );
    }

    private function handler(
        OperationRunner $runner,
        FileSecretsAdmissionTokenProvider $session,
        int $transactionLevel = 0,
        bool $stale = false,
    ): ExecuteBillingOperationHandler {
        $db = $this->createStub(Connection::class);
        $db->method('transactionLevel')->willReturn($transactionLevel);
        $databases = $this->createStub(DatabaseManager::class);
        $databases->method('connection')->willReturn($db);
        $databases->method('getConnections')->willReturn(['billing' => $db]);
        $token = $this->createStub(FinancialAdmissionPort::class);
        $token->method('readClaims')->willReturn(self::CURRENT + [
            'processRef' => 'process-a',
            'nonce' => 'nonce-a',
            'expiresAt' => '2026-12-01T13:05:00Z',
            'permittedModes' => ['active'],
        ]);
        $token->method('currentAnchor')->willReturn(array_replace(self::CURRENT, [
            'state' => 'active',
            'authorityEpoch' => $stale ? 14 : 15,
        ]));
        $callers = $this->createStub(CallerContext::class);
        $callers->method('current')->willReturn(new Caller('seller-a', 'test', 'installation-a', 'actor-a'));
        $verify = new VerifyAdmissionTokenHandler(
            $token,
            new FinancialAdmissionGuard(),
            new MockClock('2026-12-01T13:00:00Z'),
            'process-a',
        );

        return new ExecuteBillingOperationHandler(new BilliumOperationRunnerAdapter(
            $databases,
            static fn (): OperationRunner => $runner,
            static fn (): CallerContext => $callers,
            static fn (): VerifyAdmissionTokenHandler => $verify,
            static fn (): FileSecretsAdmissionTokenProvider => $session,
            'test',
        ));
    }
}
