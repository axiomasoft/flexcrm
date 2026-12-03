<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AiMetering\Application\Services;

use FlexCrm\Modules\AiMetering\Application\Ports\MeteringLedger;
use FlexCrm\Modules\AiMetering\Domain\Problems\AiMeteringProblems;
use FlexCrm\Modules\AiMetering\Domain\MeteringRequest;
use stdClass;

final readonly class MeteringReservation
{
    public function __construct(private MeteringLedger $ledger) {}

    public function require(MeteringRequest $request): stdClass
    {
        return $this->ledger->record($request->scope, $request->attempt(), $request->reservation())
            ?? throw AiMeteringProblems::conflict();
    }

    /** @return array<string, mixed> */
    public function plan(stdClass $record): array
    {
        return $this->ledger->intent($record, 'reserve')->request ?? throw AiMeteringProblems::unavailable();
    }

    public function assertFence(MeteringRequest $request, stdClass $record): void
    {
        if ($request->fence() !== (int) $record->dispatch_fence) {
            throw AiMeteringProblems::conflict();
        }
    }

    /** @return array{reservation_id: string, attempt_key: string} */
    public static function binding(stdClass $record): array
    {
        return ['reservation_id' => $record->tariffler_reservation_id, 'attempt_key' => $record->attempt_key];
    }

    public static function dispatchAttempt(string $attempt): string
    {
        // Tariffler canonicalizes UUID attempts in its command payload and reservation row.
        return preg_match('/\A[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}\z/i', $attempt) === 1
            ? strtolower($attempt) : $attempt;
    }
}
