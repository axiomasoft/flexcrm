<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Spreadsheets\Domain\Command;

use FlexCrm\Modules\Spreadsheets\Contracts\SheetScope;
use FlexCrm\Modules\Spreadsheets\Contracts\SheetTarget;
use stdClass;

interface SheetCommandJournal
{
    public function find(
        SheetLockedMutationPort $mutation,
        SheetScope $scope,
        SheetTarget $target,
        string $document,
        string $command,
    ): ?stdClass;

    /** @return array{string, string} */
    public function claim(
        SheetLockedMutationPort $mutation,
        SheetScope $scope,
        SheetTarget $target,
        SheetCommandState $state,
        SheetCommandInput $input,
        ?stdClass $previous,
    ): array;

    /** @return array<string, mixed>|null */
    public function outcome(SheetLockedMutationPort $mutation, stdClass $row, SheetCommandInput $input): ?array;

    public function assertBase(SheetLockedMutationPort $mutation, SheetCommandState $state, SheetCommandInput $input): void;

    public function assertLease(SheetLockedMutationPort $mutation, string $id, string $token): void;

    /** @param array<string, mixed> $outcome */
    public function settle(SheetLockedMutationPort $mutation, string $id, string $token, array $outcome): void;
}
