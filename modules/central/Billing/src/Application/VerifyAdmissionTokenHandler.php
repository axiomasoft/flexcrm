<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Billing\Application;

use DateTimeImmutable;
use FlexCrm\Modules\Billing\Contracts\FinancialAdmissionPort;
use FlexCrm\Modules\Billing\Domain\BillingAdmissionDeniedException;
use FlexCrm\Modules\Billing\Domain\BillingScope;
use FlexCrm\Modules\Billing\Domain\FinancialAdmissionGuard;
use Psr\Clock\ClockInterface;

final readonly class VerifyAdmissionTokenHandler
{
    public function __construct(
        private FinancialAdmissionPort $tokens,
        private FinancialAdmissionGuard $guard,
        private ClockInterface $clock,
        private string $processRef,
    ) {}

    /** @return array<string, string|int|list<string>|DateTimeImmutable> */
    public function handle(BillingScope $scope, string $mode): array
    {
        if ($this->processRef === '') {
            throw new BillingAdmissionDeniedException('Financial admission process is unconfigured.');
        }

        $claims = $this->tokens->readClaims();
        $anchor = $this->tokens->currentAnchor(
            $scope->installationRef,
            $scope->sellerRef,
            $scope->environment,
            $scope->intentOwnerNamespace,
        );

        return $this->guard->verify($claims, $anchor, $scope, $mode, $this->processRef, $this->clock->now());
    }
}
