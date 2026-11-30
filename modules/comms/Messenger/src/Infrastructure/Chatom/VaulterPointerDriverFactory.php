<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Infrastructure\Chatom;

use Chatom\Plugins\Contracts\DriverFactory;
use Chatom\Plugins\Enums\DriverKind;
use Illuminate\Contracts\Container\Container;

final class VaulterPointerDriverFactory implements DriverFactory
{
    public function make(Container $container, DriverKind $kind, string $name): VaulterPointerDriver
    {
        return $container->make(VaulterPointerDriver::class);
    }
}
