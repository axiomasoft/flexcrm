<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Contracts;

interface IdempotencyRepository
{
    /**
     * Begin an idempotent command inside an active tenant transaction.
     *
     * Returns the previously stored result (`status` + `payload`) on replay,
     * or null when the caller acquired the new idempotency slot.
     *
     * @return array{status: int, payload: array<string, mixed>}|null
     */
    public function begin(string $companyId, string $scope, string $key, string $inputHash): ?array;

    /** @param array<string, mixed> $payload */
    public function complete(string $companyId, string $scope, string $key, int $status, array $payload): void;
}
