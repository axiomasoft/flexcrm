<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Domain\SavedView;

final readonly class SavedViewVisibility
{
    /** @param list<string> $departmentPaths @param list<string> $memberGroupIds */
    public function __construct(public array $departmentPaths = [], public array $memberGroupIds = []) {}
}
