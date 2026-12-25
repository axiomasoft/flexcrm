<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AiMetering\Application\Ports;

use Closure;
use DateTimeImmutable;
use FlexCrm\Modules\AiMetering\Domain\MeteringScope;
use stdClass;

interface CreditReservations
{
    public function preview(MeteringScope $scope, stdClass $route, string $credits, bool $overdraft): void;

    /** @return Closure(stdClass): (?stdClass) */
    public function prepareReserve(MeteringScope $scope, stdClass $route, string $credits, string $effectKey): Closure;

    public function current(string $id): stdClass;

    public function dispatchPermitted(MeteringScope $scope, stdClass $hold, stdClass $policy): bool;

    public function authorize(MeteringScope $scope, string $id, string $attempt, int $version, int $fence, string $key): bool;

    /** @return array{dispatch_fence: int, state_version: int, lease_until: string}|null */
    public function renew(MeteringScope $scope, string $id, int $version, int $fence, DateTimeImmutable $lease, string $key): ?array;

    /** @return Closure(): bool */
    public function prepareRelease(MeteringScope $scope, stdClass $row, string $key, ?string $evidence): Closure;

    public function release(MeteringScope $scope, stdClass $row, string $key, ?string $evidence): bool;

    public function expire(stdClass $row): void;
}
