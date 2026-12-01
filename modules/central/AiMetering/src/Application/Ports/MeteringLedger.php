<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AiMetering\Application\Ports;

use Closure;
use FlexChassis\Wire\Client\WireDeadlineBudget;
use FlexCrm\Modules\AiMetering\Domain\MeteringRequest;
use FlexCrm\Modules\AiMetering\Domain\MeteringScope;
use FlexCrm\Modules\AiMetering\Domain\ProviderReceipt;
use stdClass;

interface MeteringLedger
{
    public function assertOutsideTransaction(): void;

    public function assertBinding(MeteringScope $scope): void;

    /**
     * @template T
     * @param Closure(): T $work
     * @return T
     */
    public function transaction(MeteringScope $scope, string $attempt, ?WireDeadlineBudget $deadline, Closure $work): mixed;

    public function record(MeteringScope $scope, string $attempt, ?string $reservation = null): ?stdClass;

    public function start(MeteringScope $scope, string $attempt): stdClass;

    /** @param array<string, mixed> $fields */
    public function update(stdClass $record, string $state, array $fields = []): void;

    public function policy(MeteringScope $scope): stdClass;

    public function route(MeteringScope $scope): stdClass;

    /** @return array{committed: string, held: string} */
    public function monthlyUsage(string $route, ?string $exclude = null, ?string $admittedAt = null): array;

    public function publishCreditThresholds(stdClass $record, string $route, string $cap, string $credits): void;

    public function intent(stdClass $record, string $kind, ?MeteringRequest $request = null): ?stdClass;

    /** @param array<string, mixed> $data */
    public function prepare(stdClass $record, MeteringRequest $request, string $kind, array $data = [], string $credits = '0'): stdClass;

    /** @param array<string, mixed> $result */
    public function finish(stdClass $intent, array $result, bool $succeeded = true): void;

    public function pinReceipt(stdClass $record, ProviderReceipt $receipt): void;

    /** @return list<stdClass> */
    public function expired(int $limit): array;
}
