<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SavedViews\Application\Actions;

final readonly class ShareSavedViewOutput
{
    /**
     * @param list<array<string, string|int|bool|null>> $shares
     */
    public function __construct(
        public string $viewId,
        public int $version,
        public array $shares,
    ) {}
}
