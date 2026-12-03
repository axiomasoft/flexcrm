<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Boards\Application\Actions;

use FlexCrm\Sdk\Attributes\FromRoute;

final readonly class ConfigureBoardColumnsInput
{
    public function __construct(
        #[FromRoute('boardId')]
        public string $boardId,
        public string $columnsSpecJson,
        public ?string $boardTitle = null,
        public ?string $columnMode = null,
        public ?string $entityType = null,
        public ?string $projectId = null,
        public ?string $subGroupByField = null,
        public ?int $expectedVersion = null,
    ) {}

    /**
     * @param list<array<string, mixed>> $columns
     */
    #[\NoDiscard]
    public static function fromColumns(
        string $boardId,
        array $columns,
        ?string $boardTitle = null,
        ?string $columnMode = null,
        ?string $entityType = null,
        ?string $projectId = null,
        ?string $subGroupByField = null,
        ?int $expectedVersion = null,
    ): self {
        return new self(
            boardId: $boardId,
            columnsSpecJson: json_encode($columns, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            boardTitle: $boardTitle,
            columnMode: $columnMode,
            entityType: $entityType,
            projectId: $projectId,
            subGroupByField: $subGroupByField,
            expectedVersion: $expectedVersion,
        );
    }
}
