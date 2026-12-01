<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AiMetering\Infrastructure;

use ControLLM\Tariffler\AiCreditsMeterDefinition;
use Packman\Plugins\Contracts\Registry\ExtensionPlugin;
use Packman\Plugins\Data\Plugin\PluginManifest;
use Packman\Plugins\Laravel\PluginRegistrar;
use Tariffler\Quotas\Contracts\MeterDefinition;

final class AiCreditsTarifflerPlugin implements ExtensionPlugin
{
    public function manifest(): PluginManifest
    {
        return new PluginManifest(
            id: 'flexcrm.ai-metering',
            requires: ['controllm.core', 'tariffler.quotas'],
            databases: ['pgsql'],
        );
    }

    public function register(PluginRegistrar $registrar): void
    {
        $registrar->contributeSlot(
            MeterDefinition::class,
            AiCreditsMeterDefinition::METER_ID,
            AiCreditsMeterDefinition::class,
            priority: 0,
            key: 'ai.credits',
        );
    }
}
