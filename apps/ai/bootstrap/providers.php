<?php

declare(strict_types=1);

use FlexCrm\Modules\AgentRuntime\Infrastructure\Metering\AgentRuntimeServiceProvider;
use FlexCrm\Modules\ExternalEgress\Infrastructure\ExternalEgressServiceProvider;
use FlexCrm\Modules\McpHub\Infrastructure\McpHubServiceProvider;
use Packman\PackmanServiceProvider;
use Packman\Plugins\Laravel\PluginsServiceProvider;
use Packman\Schema\Laravel\SchemaServiceProvider;
use Proxyma\Laravel\ProxymaServiceProvider;

return [
    PackmanServiceProvider::class,
    PluginsServiceProvider::class,
    SchemaServiceProvider::class,
    ProxymaServiceProvider::class,
    ExternalEgressServiceProvider::class,
    AgentRuntimeServiceProvider::class,
    McpHubServiceProvider::class,
];
