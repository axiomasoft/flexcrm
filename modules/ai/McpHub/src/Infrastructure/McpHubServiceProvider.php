<?php

declare(strict_types=1);

namespace FlexCrm\Modules\McpHub\Infrastructure;

use FlexCrm\Modules\McpHub\Application\Services\CanonicalToolRegistry;
use FlexCrm\Modules\McpHub\Application\Services\PromptCacheCompiler;
use FlexCrm\Modules\McpHub\Contracts\CanonicalJson;
use FlexCrm\Modules\McpHub\Contracts\McpQuotaRepository;
use FlexCrm\Modules\McpHub\Contracts\OperationInvoker;
use FlexCrm\Modules\McpHub\Contracts\PrincipalAuthority;
use FlexCrm\Modules\McpHub\Infrastructure\KnowKit\KnowKitServerFactory;
use FlexCrm\Modules\McpHub\Infrastructure\Repositories\RedisMcpQuotaRepository;
use FlexCrm\Modules\McpHub\Infrastructure\Wire\CrmPrincipalAuthority;
use FlexCrm\Modules\McpHub\Infrastructure\Wire\McpWireClient;
use FlexCrm\Modules\McpHub\Infrastructure\Console\LintMcpCatalogCommand;
use FlexCrm\Modules\McpHub\Infrastructure\Wire\WireCanonicalJson;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Redis\Factory;
use Illuminate\Foundation\Http\Middleware\ConvertEmptyStringsToNull;
use Illuminate\Foundation\Http\Middleware\TrimStrings;
use Illuminate\Http\Request;
use Illuminate\Support\ServiceProvider;

final class McpHubServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        McpHubBindings::registerContributors($this->app);
        $this->app->bind(CanonicalJson::class, WireCanonicalJson::class);
        $this->app->bind(CanonicalToolRegistry::class, McpHubBindings::catalog(...));
        $this->app->bind(McpScopeAuthenticator::class, McpHubBindings::authenticator(...));
        $this->app->bind(PromptCacheCompiler::class, McpHubBindings::compiler(...));
        $this->app->bind(KnowKitServerFactory::class, McpHubBindings::server(...));
        $this->app->bind(McpWireClient::class, McpHubBindings::wireClient(...));
        $this->app->bind(OperationInvoker::class, McpHubBindings::operationInvoker(...));
        $this->app->bind(PrincipalAuthority::class, CrmPrincipalAuthority::class);
        $this->app->bind(McpQuotaRepository::class, static fn (Application $app) => new RedisMcpQuotaRepository(
            $app->make(Factory::class), $app['config']->get('knowkit.mcp_bridge.redis_connection'),
        ));
    }

    public function boot(): void
    {
        // The MCP controller authenticates before decoding the original JSON body.
        $isMcpRequest = static fn (Request $request): bool => $request->is('mcp/v1', 'mcp/v1/*');
        TrimStrings::skipWhen($isMcpRequest);
        ConvertEmptyStringsToNull::skipWhen($isMcpRequest);
        $this->loadRoutesFrom($this->app->basePath('routes/mcp.php'));
        if ($this->app->runningInConsole()) {
            $this->commands([LintMcpCatalogCommand::class]);
        }
    }
}
