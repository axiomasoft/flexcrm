<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction\Domain;

use Packman\Plugins\Contracts\Registry\ExtensionPlugin;
use Packman\Plugins\Data\Plugin\PluginManifest;
use Packman\Plugins\Laravel\PluginRegistrar;

final class ConstructionExtensionPlugin implements ExtensionPlugin
{
    public function manifest(): PluginManifest
    {
        return new PluginManifest(id: 'flexcrm.construction', version: '1.0.0');
    }

    public function register(PluginRegistrar $registrar): void {}
}
