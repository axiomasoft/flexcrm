<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AiMetering\Domain;

final readonly class MeteringScope
{
    public function __construct(public string $account, public string $company, public string $incarnation) {}

    public function effectKey(string $attempt, string $kind): string
    {
        return hash('sha256', implode("\n", ['ai-metering-v2', $this->account, $this->company, $this->incarnation, $attempt, $kind]));
    }
}
