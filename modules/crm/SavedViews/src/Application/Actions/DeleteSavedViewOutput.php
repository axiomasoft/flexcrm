<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SavedViews\Application\Actions;

final readonly class DeleteSavedViewOutput
{
    public function __construct(
        public string $viewId,
        public bool $deleted,
    ) {}
}
