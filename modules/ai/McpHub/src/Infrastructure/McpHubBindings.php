<?php

declare(strict_types=1);

namespace FlexCrm\Modules\McpHub\Infrastructure;

use FlexChassis\Wire\Client\CurlWireTransport;
use FlexChassis\Wire\Client\WireClient;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexChassis\Wire\WireOperation;
use FlexChassis\Wire\WireProtocol;
use FlexCrm\Modules\McpHub\Application\Services\CanonicalToolRegistry;
use FlexCrm\Modules\McpHub\Application\Services\ProgressiveToolContributor;
use FlexCrm\Modules\McpHub\Application\Services\PromptCacheCompiler;
use FlexCrm\Modules\McpHub\Application\Services\ToolSchemaValidator;
use FlexCrm\Modules\McpHub\Contracts\CanonicalJson;
use FlexCrm\Modules\McpHub\Contracts\McpToolContributor;
use FlexCrm\Modules\McpHub\Infrastructure\KnowKit\KnowKitServerFactory;
use FlexCrm\Modules\McpHub\Infrastructure\Repositories\PublishedToolCatalog;
use FlexCrm\Modules\McpHub\Infrastructure\Wire\McpWireClient;
use FlexCrm\Modules\McpHub\Infrastructure\Wire\WireOperationInvoker;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\DatabaseManager;
use KnowKit\Bridge\Mcp\Server\McpToolSlot;
use KnowKit\Bridge\Mcp\Server\StatelessMcpServer;
use LogicException;

final class McpHubBindings
{
    public static function registerContributors(Application $app): void
    {
        $app->tag(ProgressiveToolContributor::class, McpToolSlot::SLOT_NAME);
        foreach (['crm', 'files', 'messenger', 'feed'] as $cell) {
            $id = PublishedToolCatalog::class.'.'.$cell;
            $app->bind($id, static fn (Application $app) => new PublishedToolCatalog(
                $app->basePath('../../contracts/'.$cell.'/mcp-tools.json'), $app->make(JcsCanonicalizer::class),
            ));
            $app->tag($id, McpToolSlot::SLOT_NAME);
        }
    }

    /** @return iterable<\stdClass> */
    public static function descriptors(Application $app): iterable
    {
        foreach ($app->tagged(McpToolSlot::SLOT_NAME) as $contributor) {
            if (!$contributor instanceof McpToolContributor) {
                throw new LogicException('Invalid MCP slot contributor.');
            }
            yield from $contributor->descriptors();
        }
    }

    public static function catalog(Application $app): CanonicalToolRegistry
    {
        $registry = new CanonicalToolRegistry(
            $app->make(ToolSchemaValidator::class), $app->make(CanonicalJson::class),
        );
        foreach (self::descriptors($app) as $descriptor) {
            $registry->register($descriptor);
        }

        return $registry;
    }

    public static function authenticator(Application $app): McpScopeAuthenticator
    {
        $config = $app['config']->get('knowkit.mcp_bridge');

        return new McpScopeAuthenticator($app->make(JcsCanonicalizer::class), $config['issuer'], $config['origins'], $config['public_keys']);
    }

    public static function compiler(Application $app): PromptCacheCompiler
    {
        return new PromptCacheCompiler($app['config']->get('knowkit.mcp_bridge.role_cohorts'));
    }

    public static function server(Application $app): KnowKitServerFactory
    {
        $config = $app['config']->get('knowkit.mcp_bridge');
        if ([$config['protocol_version'], $config['legacy_shim']] !== StatelessMcpServer::SUPPORTED_PROTOCOL_VERSIONS
            || $config['verify_routing_headers'] !== true || $config['cache_scopes'] !== StatelessMcpServer::ALLOWED_CACHE_SCOPES) {
            throw new LogicException('Invalid MCP transport configuration.');
        }

        return new KnowKitServerFactory($config['server'], $config['packman_slot'], $config['cache_scope'], $config['discover_ttl_ms']);
    }

    public static function wireClient(Application $app): McpWireClient
    {
        $wire = $app->make(WireProtocol::class);
        $origins = array_filter($app['config']->get('knowkit.mcp_bridge.wire_origins'));
        $client = new WireClient(
            $wire,
            new CurlWireTransport($origins, curl_init(...), curl_exec(...)),
            static fn () => $app->make(DatabaseManager::class)->getConnections(),
        );

        return new McpWireClient($client, $wire->headers);
    }

    public static function operationInvoker(Application $app): WireOperationInvoker
    {
        $path = $app->basePath('../../contracts/crm/wire-operations.json');
        $raw = is_readable($path) ? file_get_contents($path) : false;
        if ($raw === false) {
            throw new LogicException('Published CRM Wire operations are unavailable.');
        }
        $jcs = $app->make(JcsCanonicalizer::class);
        $contract = json_decode($jcs->canonicalize($raw, zeroFloat: true), flags: JSON_THROW_ON_ERROR);
        $operations = [];
        foreach ($contract->operations as $name => $operation) {
            if (!str_starts_with($name, 'crm.') || !in_array('ai', $operation->callers, true)
                || !is_bool($operation->mutation ?? null)
                || ($operation->mutation && ($operation->idempotency ?? null) !== 'jcs-sha256-v1')) {
                continue;
            }
            $toolName = match ($name) {
                'crm.crm.append_timeline_entry' => 'crm.append_timeline_note',
                default => substr($name, 4),
            };
            $operations[$toolName] = [
                'cell' => 'crm',
                'operation' => new WireOperation($name, $operation->method, $operation->path, $operation->mutation),
                'schema' => $jcs->canonicalize(json_encode($operation->request, JSON_THROW_ON_ERROR), zeroFloat: true),
            ];
        }

        return new WireOperationInvoker($app->make(McpWireClient::class), $operations, $app->make(CanonicalJson::class));
    }
}
