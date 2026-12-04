<?php

declare(strict_types=1);

namespace FlexCrm\Modules\McpHub\Infrastructure\KnowKit;

use FlexCrm\Modules\McpHub\Contracts\McpPrincipal;
use FlexCrm\Modules\McpHub\Infrastructure\McpHubBindings;
use KnowKit\Bridge\Mcp\Server\AuthenticatedMcpContext;
use KnowKit\Bridge\Mcp\Server\CanonicalToolRegistry;
use KnowKit\Bridge\Mcp\Server\DirectivePromptHandler;
use KnowKit\Bridge\Mcp\Server\McpScopeAuthenticator;
use KnowKit\Bridge\Mcp\Server\ResourceTemplateHandler;
use KnowKit\Bridge\Mcp\Server\StatelessMcpServer;
use KnowKit\Domain\ActorId;
use KnowKit\Domain\Decimal;
use KnowKit\Domain\InstanceId;
use KnowKit\Domain\KbId;
use KnowKit\Domain\Layers\DisclosureMode;
use KnowKit\Domain\Scope;
use KnowKit\Domain\Sha256;
use KnowKit\Domain\TenantId;
use LogicException;

final readonly class KnowKitServerFactory
{
    public function __construct(
        private string $serverClass,
        private string $slot,
        private string $cacheScope,
        public int $ttlMs,
    ) {}

    /**
     * @param array<string, mixed> $envelope
     * @param array<string, string> $headers
     * @return array{status: int, headers: array<string, string>, body: array<string, mixed>}
     */
    public function handle(McpPrincipal $principal, ToolSlotRequest $tools, array $envelope, array $headers): array
    {
        if (($envelope['method'] ?? null) === 'initialize') {
            $envelope['method'] = 'server/discover';
        }
        $body = $this->make($principal, $tools)->handle($envelope, $headers);
        $status = 200;
        if (isset($body['error']) && is_array($body['error'])) {
            $httpStatus = $body['error']['data']['httpStatus'] ?? null;
            $status = is_int($httpStatus) ? $httpStatus : match ($body['error']['code'] ?? -32603) {
                -32001 => 401,
                -32003 => 403,
                -32601 => 404,
                default => 400,
            };
        }

        return ['status' => $status, 'headers' => [], 'body' => $body];
    }

    private function make(McpPrincipal $principal, ToolSlotRequest $tools): StatelessMcpServer
    {
        if ($this->serverClass !== StatelessMcpServer::class || $this->slot !== McpHubBindings::TOOL_SLOT) {
            throw new LogicException('Invalid upstream MCP server or slot binding.');
        }
        $identity = $principal->identity;
        $scope = new Scope(
            new TenantId(self::uuidAsUlid($identity->accountId)),
            new KbId(self::uuidAsUlid((string) $identity->companyId)),
            new ActorId(self::uuidAsUlid($identity->actorId)),
            'flexcrm.mcp',
            new Decimal((string) $identity->policyEpoch),
            new Sha256(hash('sha256', implode(':', [
                $identity->accountId, $identity->incarnation, $identity->companyId,
                $identity->companyMode, $identity->actorId, $identity->activeRoleId, $identity->roleRevision,
                $identity->accessEpoch, $identity->orgEpoch, $principal->actorKind, $principal->delegationRunId,
            ]))),
        );
        $context = new AuthenticatedMcpContext(InstanceId::fromString('flexcrm-ai'), $scope, [], DisclosureMode::IndexOnly);
        $authenticator = new class($context) implements McpScopeAuthenticator {
            public function __construct(private readonly AuthenticatedMcpContext $verified) {}

            public function authenticate(array $transportHeaders): AuthenticatedMcpContext
            {
                return $this->verified;
            }
        };
        $registry = new CanonicalToolRegistry($tools->tools());

        return new ($this->serverClass)(
            $authenticator,
            $registry,
            new ResourceTemplateHandler(new UnavailableMcpResources()),
            new DirectivePromptHandler(),
            $this->ttlMs,
            $this->cacheScope === 'catalog' ? 'catalog' : 'tenant',
        );
    }

    private static function uuidAsUlid(string $uuid): string
    {
        $bits = '00';
        foreach (str_split(str_replace('-', '', $uuid), 2) as $byte) {
            $bits .= str_pad(decbin(hexdec($byte)), 8, '0', STR_PAD_LEFT);
        }
        $alphabet = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';
        $id = '';
        foreach (str_split($bits, 5) as $group) {
            $id .= $alphabet[bindec($group)];
        }

        return $id;
    }
}
