<?php

declare(strict_types=1);

namespace FlexChassis\Wire\Jcs;

use FlexChassis\Kernel\Json\DuplicateJsonKeyException as KernelDuplicateJsonKeyException;

if (!class_exists(DuplicateJsonKeyException::class, false)) {
    class_alias(KernelDuplicateJsonKeyException::class, DuplicateJsonKeyException::class);
}
