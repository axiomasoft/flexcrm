<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Infrastructure\Chatom;

use Chatom\Plugins\Contracts\ChatomExtension;
use Chatom\Plugins\Data\PrunerDefinition;
use Chatom\Plugins\Enums\DriverKind;
use Chatom\Plugins\PluginRegistrar;
use Packman\Plugins\Contracts\Registry\ExtensionPlugin;
use Packman\Plugins\Data\Plugin\PluginManifest;
use Packman\Plugins\Laravel\PluginRegistrar as PackmanRegistrar;

final class FlexCrmMessengerPlugin implements ExtensionPlugin, ChatomExtension
{
    public function manifest(): PluginManifest
    {
        return new PluginManifest(id: 'flexcrm.messenger', version: '1.0.0', requires: ['chatom.core']);
    }

    public function register(PackmanRegistrar $registrar): void {}

    public function contribute(PluginRegistrar $registrar): void
    {
        $registrar
            ->driver(DriverKind::Storage, 'vaulter_pointer', VaulterPointerDriverFactory::class)
            ->prunerDefinition(new PrunerDefinition('flexcrm.messenger.agent-replies', AgentReplySlotPruner::class));
    }
}
