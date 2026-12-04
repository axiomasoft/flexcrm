<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Application\Actions;

final readonly class RedeemSiblingLaunchTokenInput
{
    public function __construct(
        public string $launchToken,
        public string $expectedAudience,
        public string $nonce,
    ) {}
}
