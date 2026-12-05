<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Spreadsheets\Application\Actions;

final readonly class ApplySheetProposalInput
{
    /** @param list<array{r: int, c: int, v?: string|int|bool|null, f?: ?string, t?: ?int}> $cells */
    public function __construct(
        public string $nodeId,
        public string $sheetId,
        public string $readToken,
        public array $cells,
        public ?string $confirmationToken = null,
    ) {}
}
