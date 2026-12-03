<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Boards\Application\Actions;

final readonly class ConfigureBoardColumnsOutput
{
    /**
     * @param list<array<string, string|int|bool|null>> $columns
     */
    public function __construct(
        public string $boardId,
        public string $columnMode,
        public int $version,
        public array $columns,
    ) {}
}
