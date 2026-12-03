<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Contracts;

interface MergeEventPublisher
{
    public function publish(
        RecordType $type,
        string $survivor,
        string $victim,
        int $version,
        string $traceparent,
    ): void;
}
