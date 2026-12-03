<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Spreadsheets\Application\Dtos;

final readonly class IssueSheetCollabTokenInput
{
    public function __construct(
        public string $node,
    ) {}
}
