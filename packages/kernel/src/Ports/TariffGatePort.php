<?php

declare(strict_types=1);

namespace FlexChassis\Kernel\Ports;

/**
 * @deprecated Use \FlexChassis\Kernel\Entitlements\TariffGatePort instead.
 */
if (! interface_exists(TariffGatePort::class, false)) {
    class_alias(\FlexChassis\Kernel\Entitlements\TariffGatePort::class, TariffGatePort::class);
}
