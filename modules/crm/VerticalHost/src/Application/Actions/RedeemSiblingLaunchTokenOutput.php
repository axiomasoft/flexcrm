<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Application\Actions;

final readonly class RedeemSiblingLaunchTokenOutput
{
    /**
     * @param list<string> $grantedCapabilities
     */
    public function __construct(
        public string $accessToken,
        public string $tokenType,
        public int $expiresInSeconds,
        public string $audience,
        public string $seatAccessMode,
        public string $tariffSlot,
        public string $seatAllocationId,
        public array $grantedCapabilities,
        public int $revEpoch,
        public int $roleEpoch,
        public int $appSeatEpoch,
    ) {}
}
