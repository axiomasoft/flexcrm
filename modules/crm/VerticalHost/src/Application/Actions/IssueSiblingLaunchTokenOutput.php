<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Application\Actions;

final readonly class IssueSiblingLaunchTokenOutput
{
    public function __construct(
        public string $launchToken,
        public string $audience,
        public string $nonce,
        public string $jti,
        public int $expiresInSeconds,
    ) {}
}
