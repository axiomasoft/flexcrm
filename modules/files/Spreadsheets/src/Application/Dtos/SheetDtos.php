<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Spreadsheets\Application\Dtos;

use FlexChassis\Kernel\Scope\ScopeContext;
use Vaulter\Drive\Operations\DriveContext;

final readonly class SheetPayloadOutput implements \JsonSerializable
{
    /**
     * @param array<array-key, mixed> $payload
     */
    public function __construct(
        public array $payload = [],
    ) {}

    /** @return array<array-key, mixed> */
    public function jsonSerialize(): array
    {
        return $this->payload;
    }
}

final readonly class SheetExecutionScope
{
    public function __construct(
        public ScopeContext $scope,
        public DriveContext $driveContext,
        public ?string $ifMatch = null,
    ) {}
}

final readonly class GetSheetProjectionInput
{
    public function __construct(
        public string $node,
        public string $sheetId,
        public string $range,
        public int|string $limit = 1_000,
    ) {}
}

final readonly class CommitSheetCommandsInput
{
    /**
     * @param list<array<string, mixed>> $commands
     * @param array<string, int> $pv
     */
    public function __construct(
        public string $node,
        public string $commandId,
        public int $expectedGeneration,
        public array $commands,
        public array $pv,
        public ?string $policy = null,
        public ?string $ifMatch = null,
    ) {}
}

final readonly class IssueSheetCollabTokenInput
{
    public function __construct(
        public string $node,
    ) {}
}
