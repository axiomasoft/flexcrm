<?php

declare(strict_types=1);

namespace FlexCrm\Modules\McpHub\Presentation;

use FlexCrm\Modules\McpHub\Infrastructure\FlexMcpScopeAuthenticator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * RFC 9728 OAuth 2.0 Protected Resource Metadata endpoint (`GET /.well-known/oauth-protected-resource`).
 */
final readonly class OAuthProtectedResourceMetadataController
{
    /**
     * @param list<string> $authorizationServers
     * @param list<string> $scopesSupported
     */
    public function __construct(
        private string $resource = FlexMcpScopeAuthenticator::CANONICAL_RESOURCE_URI,
        private array $authorizationServers = ['https://id.flexcrm.ru'],
        private array $scopesSupported = [
            'mcp:tools',
            'ai.mcp.discover',
            'ai.rag.read',
            'office_ai.use',
            'aifina:mcp',
        ],
    ) {}

    public function __invoke(?Request $request = null): JsonResponse
    {
        return new JsonResponse(
            data: $this->metadata(),
            status: 200,
            headers: [
                'Cache-Control' => 'public, max-age=300',
                'Content-Type' => 'application/json',
            ],
        );
    }

    /**
     * @return array{
     *   resource: string,
     *   authorization_servers: list<string>,
     *   scopes_supported: list<string>,
     *   bearer_methods_supported: list<'header'>
     * }
     */
    #[\NoDiscard]
    public function metadata(): array
    {
        return [
            'resource' => $this->resource,
            'authorization_servers' => $this->authorizationServers,
            'scopes_supported' => $this->scopesSupported,
            'bearer_methods_supported' => ['header'],
        ];
    }
}
