<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Domain\Timeline;

use DateTimeImmutable;
use FlexCrm\Modules\Sales\Contracts\CrmProblem;

final readonly class TimelineCursor
{
    public function __construct(public string $id, public DateTimeImmutable $occurredAt)
    {
        if (preg_match('/\A[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}\z/', $id) !== 1) {
            throw CrmProblem::invalidInput();
        }
    }

    public function timestamp(): string
    {
        return $this->occurredAt->format('Y-m-d\TH:i:s.uP');
    }
}
