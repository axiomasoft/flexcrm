<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Domain\Dependency;

enum DependencyType: string
{
    case FinishToStart = 'FS';
    case StartToStart = 'SS';
    case FinishToFinish = 'FF';
    case StartToFinish = 'SF';
}
