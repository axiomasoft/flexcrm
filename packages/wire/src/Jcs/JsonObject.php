<?php

declare(strict_types=1);

namespace FlexChassis\Wire\Jcs;

use FlexChassis\Kernel\Json\JsonObject as KernelJsonObject;

if (!class_exists(JsonObject::class, false)) {
    class_alias(KernelJsonObject::class, JsonObject::class);
}
