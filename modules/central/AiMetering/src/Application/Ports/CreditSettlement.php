<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AiMetering\Application\Ports;

use Closure;
use FlexCrm\Modules\AiMetering\Domain\MeteringScope;
use stdClass;

interface CreditSettlement
{
    public function assertOverdraftEligible(MeteringScope $scope, stdClass $row): void;

    /** @return Closure(): array{credits: string, digest: string} */
    public function prepareCapture(MeteringScope $scope, stdClass $row, stdClass $intent, bool $overdraft): Closure;

    /** @return Closure(): array{credits: string, digest: string} */
    public function prepareRefund(MeteringScope $scope, stdClass $row, stdClass $intent): Closure;
}
