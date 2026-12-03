<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Spreadsheets\Domain\Command;

use FlexCrm\Modules\Spreadsheets\Contracts\SheetScope;
use FlexCrm\Modules\Spreadsheets\Contracts\SheetTarget;
use stdClass;

interface SheetCommandJournal
{
    public function find(
        SheetLockedMutation $mutation,
        SheetScope $scope,
        SheetTarget $target,
        string $document,
        string $command,
    ): ?stdClass;

    /** @return array{string, string} */
    public function claim(
        SheetLockedMutation $mutation,
        SheetScope $scope,
        SheetTarget $target,
        SheetCommandState $state,
        SheetCommandInput $input,
        ?stdClass $previous,
    ): array;

    /** @return array<string, mixed>|null */
    public function outcome(SheetLockedMutation $mutation, stdClass $row, SheetCommandInput $input): ?array;

    public function assertBase(SheetLockedMutation $mutation, SheetCommandState $state, SheetCommandInput $input): void;

    public function assertLease(SheetLockedMutation $mutation, string $id, string $token): void;

    /** @param array<string, mixed> $outcome */
    public function settle(SheetLockedMutation $mutation, string $id, string $token, array $outcome): void;
}
