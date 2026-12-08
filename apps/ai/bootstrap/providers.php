<?php

declare(strict_types=1);

use AgenToolsPlatform\Laravel\AgenToolsServiceProvider;
use FlexCrm\Ai\Providers\AppServiceProvider;
use FlexCrm\Ai\Tenancy\AiTenantBoundaryServiceProvider;
use FlexCrm\Modules\AgentRuntime\Infrastructure\AgentRuntimeServiceProvider;
use FlexCrm\Modules\AgentRuntime\Infrastructure\Metering\AgentRuntimeServiceProvider as AgentMeteringServiceProvider;
use FlexCrm\Modules\ExternalEgress\Infrastructure\ExternalEgressServiceProvider;
use FlexCrm\Modules\KnowledgeRag\Infrastructure\KnowledgeRagServiceProvider;
use FlexCrm\Modules\McpHub\Infrastructure\McpHubServiceProvider;
use Packman\PackmanServiceProvider;
use Packman\Plugins\Laravel\PluginsServiceProvider;
use Packman\Schema\Laravel\SchemaServiceProvider;
use Proxyma\Laravel\ProxymaServiceProvider;

return [
    AiTenantBoundaryServiceProvider::class,
    PackmanServiceProvider::class,
    PluginsServiceProvider::class,
    SchemaServiceProvider::class,
    ProxymaServiceProvider::class,
    ExternalEgressServiceProvider::class,
    AgenToolsServiceProvider::class,
    AgentMeteringServiceProvider::class,
    AgentRuntimeServiceProvider::class,
    McpHubServiceProvider::class,
    KnowledgeRagServiceProvider::class,
    AppServiceProvider::class,
];
