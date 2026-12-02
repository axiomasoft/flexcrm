<?php

declare(strict_types=1);

namespace FlexChassis\Wire\Jcs;

use FlexChassis\Kernel\Json\JcsDigest as KernelJcsDigest;

if (!class_exists(JcsDigest::class, false)) {
    class_alias(KernelJcsDigest::class, JcsDigest::class);
}
