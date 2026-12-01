<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AiMetering\Application\Services;

use FlexCrm\Modules\AiMetering\Application\Actions\AuthorizeDispatchAction;
use FlexCrm\Modules\AiMetering\Application\Actions\PreviewBudgetAction;
use FlexCrm\Modules\AiMetering\Application\Actions\RefundCreditsAction;
use FlexCrm\Modules\AiMetering\Application\Actions\ReleaseCreditsAction;
use FlexCrm\Modules\AiMetering\Application\Actions\RenewReservationAction;
use FlexCrm\Modules\AiMetering\Application\Actions\ReservationStatusAction;
use FlexCrm\Modules\AiMetering\Application\Actions\ReserveCreditsAction;
use FlexCrm\Modules\AiMetering\Application\Actions\SettleCreditsAction;
use FlexCrm\Modules\AiMetering\Domain\MeteringRequest;
use FlexCrm\Modules\AiMetering\Domain\MeteringResult;
use InvalidArgumentException;

final readonly class AiMeteringOperations
{
    public function __construct(
        private PreviewBudgetAction $preview,
        private ReserveCreditsAction $reserve,
        private AuthorizeDispatchAction $authorize,
        private SettleCreditsAction $settle,
        private ReleaseCreditsAction $release,
        private RefundCreditsAction $refund,
        private RenewReservationAction $renew,
        private ReservationStatusAction $status,
    ) {}

    public function execute(string $operation, MeteringRequest $request): MeteringResult
    {
        return match ($operation) {
            'budget-preview' => $this->preview->execute($request),
            'reserve-v2' => $this->reserve->execute($request),
            'authorize-dispatch' => $this->authorize->execute($request),
            'capture-v2' => $this->settle->execute($request, overdraft: false),
            'record-overdraft-v2' => $this->settle->execute($request, overdraft: true),
            'release-v2' => $this->release->execute($request),
            'refund-v2' => $this->refund->execute($request),
            'renew-v2' => $this->renew->execute($request),
            'status-v2' => $this->status->execute($request),
            default => throw new InvalidArgumentException('Unknown AI metering operation.'),
        };
    }
}
