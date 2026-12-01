<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Presentation\Http;

use Attribute;

#[Attribute(Attribute::TARGET_METHOD)]
final readonly class RequiresPermission
{
    public function __construct(public string $permission) {}
}
