<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Spreadsheets\Domain\Command;

final readonly class SheetCommandState
{
    public const string DOCUMENT_TYPE = 'vaulter/spreadsheet';

    public function __construct(
        public string $documentId,
        public string $nodeId,
        public string $type,
        public string $writeMode,
        public ?string $protocol,
        public bool $pending,
        public SheetMarker $marker,
        public bool $isWorkbookContent,
        public object $content,
    ) {}
}
