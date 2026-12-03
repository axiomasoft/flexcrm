<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Settings\Application\Queries;

final readonly class ListSettingDefinitionsOutput
{
    /**
     * @param list<array<string, string|int|bool|null>> $items
     */
    public function __construct(
        public array $items,
        public ?string $nextCursor = null,
    ) {}
}
