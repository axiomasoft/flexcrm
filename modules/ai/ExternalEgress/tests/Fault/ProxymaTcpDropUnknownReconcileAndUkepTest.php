<?php

declare(strict_types=1);

namespace FlexCrm\Modules\ExternalEgress\Tests\Fault;

use FlexChassis\Wire\WireError;
use FlexCrm\Modules\ExternalEgress\Application\ExecuteExternalSubmissionHandler;
use FlexCrm\Modules\ExternalEgress\Contracts\GovernedEgressPort;
use FlexCrm\Modules\ExternalEgress\Domain\UnknownReconcileGuard;
use FlexCrm\Modules\ExternalEgress\Infrastructure\Ukep\DetachedCadesVerifier;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ProxymaTcpDropUnknownReconcileAndUkepTest extends TestCase
{
    public function testAnAttemptFenceDeniesAnotherPostEvenBeforeRecoveryChangesThePermit(): void
    {
        UnknownReconcileGuard::assertDispatchable('authorized', false);
        $this->expectException(WireError::class);
        UnknownReconcileGuard::assertDispatchable('authorized', true);
    }

    #[DataProvider('sendOutcomes')]
    public function testOnlyACompleteSuccessConfirmsPost(?int $code, bool $transportFailed, string $expected): void
    {
        self::assertSame($expected, UnknownReconcileGuard::afterSend($code, $transportFailed));
    }

    public static function sendOutcomes(): array
    {
        return [
            'accepted' => [202, false, 'sent'],
            'tcp drop' => [null, true, 'unknown_reconcile'],
            'truncated accepted response' => [202, true, 'unknown_reconcile'],
            'redirect to an untrusted origin' => [302, false, 'unknown_reconcile'],
            'provider error' => [503, false, 'unknown_reconcile'],
        ];
    }

    public function testUnknownProviderStatusCannotBecomeTerminal(): void
    {
        self::assertSame('reconciled_confirmed', UnknownReconcileGuard::fromProviderStatus('confirmed'));
        self::assertSame('reconciled_not_found', UnknownReconcileGuard::fromProviderStatus('not_found'));
        self::assertSame('unknown_reconcile', UnknownReconcileGuard::fromProviderStatus('pending'));
        $this->expectException(WireError::class);
        UnknownReconcileGuard::assertDispatchable('unknown_after_authorization', false);
    }

    public function testTamperedContentIsRejectedBeforeSignatureVerificationOrDispatch(): void
    {
        $egress = $this->createMock(GovernedEgressPort::class);
        $egress->expects(self::never())->method('send');
        $handler = new ExecuteExternalSubmissionHandler($egress, new DetachedCadesVerifier('/missing'));
        $this->expectException(InvalidArgumentException::class);
        $handler->verify([
            'payload_base64' => base64_encode('tampered document'),
            'signature_base64' => base64_encode('signature'),
            'payload_sha256' => hash('sha256', 'original document'),
        ]);
    }

    public function testVerifierDeploymentFailureIsFailClosed(): void
    {
        $this->expectException(RuntimeException::class);
        (new DetachedCadesVerifier('/missing'))->verify('document', 'signature', hash('sha256', 'document'));
    }
}
