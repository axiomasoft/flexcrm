<?php

declare(strict_types=1);

namespace FlexCrm\Tests\AiGateway;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Testing\ServiceComponentTestCase;
use FlexCrm\Modules\McpHub\Application\Services\AuthorizedToolCatalog;
use FlexCrm\Modules\McpHub\Infrastructure\FlexMcpScopeAuthenticator;
use FlexCrm\Modules\McpHub\Infrastructure\McpScopeAuthenticator;
use FlexCrm\Modules\McpHub\Presentation\McpController;
use FlexCrm\Modules\McpHub\Presentation\McpStreamableHttpController;
use Illuminate\Http\Request;
use Tenant\Contracts\Runtime\TenantRuntime;
use Tenant\Enums\ContextKind;

final class WorkspaceToolIsolationTest extends ServiceComponentTestCase
{
    private const string COMPANY = '0194f3a0-0005-7000-8000-000000000006';
    private const string ACTOR = '0194f3a0-0004-7000-8000-000000000005';
    private const string ROLE = '0194f3a0-0006-7000-8000-000000000007';
    private const string TOOL = 'messenger_channel_list';

    public function testMcpV1ValidBearerDoesNotBypassMissingTenantAdmission(): void
    {
        $pair = sodium_crypto_sign_keypair();
        $route = $this->app->make('router')->getRoutes()->match(Request::create('/mcp/v1', 'POST'));
        self::assertSame(McpController::class, $route->getControllerClass());
        $resource = 'https://ai.example.test/mcp/v1';
        $issuer = 'https://identity.example.test';
        $origin = 'https://client.example.test';
        $this->app['config']->set([
            'knowkit.mcp_bridge.issuer' => $issuer, 'knowkit.mcp_bridge.origins' => [$origin],
            'knowkit.mcp_bridge.resource_url' => $resource,
            'knowkit.mcp_bridge.public_keys' => ['workspace' => base64_encode(sodium_crypto_sign_publickey($pair))],
        ]);
        $claims = $this->binding() + [
            'iss' => $issuer, 'aud' => $resource, 'iat' => time(), 'exp' => time() + 45,
            'sub' => self::ACTOR, 'actor_kind' => 'user', 'company_id' => self::COMPANY, 'company_mode' => 'scoped',
            'active_role_id' => self::ROLE, 'active_role_slug' => 'auditor',
            'role_revision' => 4, 'policy_epoch' => 3, 'access_epoch' => 2, 'org_epoch' => 1,
            'tariff_features' => ['ai.mcp.enabled'], 'agent_capabilities' => ['ai.mcp.discover'],
            'active_role_capabilities' => ['ai.mcp.discover'], 'tool_allowlist' => ['flex_discover_tools'],
        ];
        $bearer = 'Bearer '.self::sign($claims, $pair, ['alg' => 'EdDSA', 'typ' => 'at+jwt', 'kid' => 'workspace']);
        $principal = $this->app->make(McpScopeAuthenticator::class)->authenticate($origin, $bearer, $resource, time());
        self::assertSame(self::ACTOR, $principal->identity->actorId);
        self::assertSame(self::COMPANY, $principal->identity->companyId);
        self::assertSame(self::ROLE, $principal->identity->activeRoleId);
        self::assertSame(['flex_discover_tools'], array_keys($this->app->make(AuthorizedToolCatalog::class)->forPrincipal($principal)));

        // F10.1 owns positive HTTP admission. Valid catalog credentials alone cannot open a tenant frame.
        $this->postJson('/mcp/v1', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], [
            'Origin' => $origin, 'Authorization' => $bearer, 'MCP-Protocol-Version' => '2026-07-28',
            'Mcp-Method' => 'tools/list', 'FlexCrm-Deadline-Remaining-Ms' => '2000',
        ])->assertForbidden()->assertJsonPath('error_code', 'tenant_context_denied')->assertJsonMissingPath('result');
        self::assertSame(ContextKind::Missing, $this->app->make(TenantRuntime::class)->current()->kind);
    }

    public function testStreamableMcpAdapterWithTestKeysIntersectsTheActiveRoleAndToolAllowlist(): void
    {
        $route = $this->app->make('router')->getRoutes()->match(Request::create('/mcp', 'POST'));
        self::assertSame(McpStreamableHttpController::class, $route->getControllerClass());
        $db = $this->runtimeConnection();
        $claims = $this->binding() + [
            'company_id' => self::COMPANY, 'actor_id' => self::ACTOR, 'active_role_id' => self::ROLE,
            'aud' => FlexMcpScopeAuthenticator::CANONICAL_RESOURCE_URI, 'exp' => time() + 45,
            'account_tariff_slots' => ['plan:base'], 'account_tariff_features' => ['messenger.core.enabled'],
            'active_role_capabilities' => ['messenger.channel.read'], 'agent_allowlist' => [self::TOOL],
            'rev_epoch' => 2, 'policy_epoch' => 3, 'role_epoch' => 4, 'app_seat_epoch' => 5,
        ];
        $pair = sodium_crypto_sign_keypair();
        $sign = static fn (array $scope): string => self::sign($scope, $pair);
        $list = ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'];
        $headers = ['FlexCrm-Mcp-Catalog-Mode' => 'full', 'MCP-Protocol-Version' => '2025-11-25'];
        $assertion = $sign($claims);
        $auth = ['FlexCrm-Assertion' => $assertion] + $headers;

        // F10.1 owns production credential wiring. A caller cannot turn plain headers into an MCP grant.
        $this->postJson('/mcp', $list, ['FlexCrm-Company-Id' => self::COMPANY, 'FlexCrm-Active-Role' => self::ROLE])
            ->assertForbidden()->assertJsonMissingPath('result');
        $this->postJson('/mcp', $list, $auth)->assertForbidden()
            ->assertJsonPath('error_code', 'tenant_context_denied')->assertJsonMissingPath('result');

        // Adapter qualification only. The deployed provider currently binds the v1 authenticator.
        $this->app->instance(FlexMcpScopeAuthenticator::class, new FlexMcpScopeAuthenticator(
            allowedOrigins: [], centralEd25519PublicKeys: sodium_crypto_sign_publickey($pair),
            redisAuthzEpochReader: static fn (): array => ['pol' => 3, 'rev' => 2, 'rol' => 4, 'seat' => 5],
            transactionLevelProbe: $db->transactionLevel(...),
        ));
        $this->postJson('/mcp', $list, $auth)->assertOk()
            ->assertJsonCount(1, 'result.tools')->assertJsonPath('result.tools.0.name', self::TOOL);

        $changed = $claims;
        $changed['company_id'] = UuidV7::generate();
        $changed['active_role_id'] = UuidV7::generate();
        $changed['active_role_capabilities'] = [];
        foreach ([
            'access.permission_denied' => $changed,
            'mcp.tool_not_in_agent_allowlist' => ['agent_allowlist' => []] + $claims,
        ] as $reason => $restricted) {
            $restrictedHeaders = ['FlexCrm-Assertion' => $sign($restricted)] + $headers;
            $this->postJson('/mcp', $list, $restrictedHeaders)->assertOk()->assertJsonPath('result.tools', []);
            $this->postJson('/mcp', [
                'jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call',
                'params' => ['name' => self::TOOL, 'arguments' => (object) []],
            ], $restrictedHeaders)->assertForbidden()->assertJsonPath('error_code', $reason)->assertJsonMissingPath('result');
        }

        $this->postJson('/mcp', [
            'jsonrpc' => '2.0', 'id' => 3, 'method' => 'tools/call',
            'params' => ['name' => self::TOOL, 'arguments' => ['filter' => ['company_id' => $changed['company_id']]]],
        ], $auth)->assertStatus(422)->assertJsonPath('error_code', 'mcp.boundary_argument_forbidden')->assertJsonMissingPath('result');

        $oldHash = $this->app->make(FlexMcpScopeAuthenticator::class)->authenticate('/mcp', $auth)->hostScopeHash;
        foreach ([
            ['role_epoch' => 3], ['company_id' => UuidV7::generate(), 'host_scope_hash' => $oldHash],
            ['active_role_id' => UuidV7::generate(), 'host_scope_hash' => $oldHash],
            ['account_id' => UuidV7::generate()], ['recovery_generation' => null],
        ] as $override) {
            $this->postJson('/mcp', $list, ['FlexCrm-Assertion' => $sign($override + $claims)] + $headers)
                ->assertForbidden()->assertJsonMissingPath('result');
            self::assertSame(ContextKind::Missing, $this->app->make(TenantRuntime::class)->current()->kind);
        }
        $this->postJson('/mcp', $list, ['FlexCrm-Assertion' => $sign(['recovery_generation' => 'stale'] + $claims)] + $headers)
            ->assertStatus(503)->assertJsonPath('error_code', 'tenant_binding_unavailable')->assertJsonMissingPath('result');
        $this->postJson('/mcp', $list, $auth)->assertOk()->assertJsonPath('result.tools.0.name', self::TOOL);
    }

    private function binding(): array
    {
        $binding = (array) $this->runtimeConnection()->selectOne(<<<'SQL'
            SELECT account_id, resource_ref, incarnation, recovery_generation
            FROM public.tenant_binding WHERE singleton AND owner_id = 'tenant-postgres' AND plane_kind = 'tenant_data'
            SQL);
        self::assertSame('account:'.$binding['account_id'], $binding['resource_ref']);
        $this->app['config']->set('runtime.tenant_binding', $binding);

        return $binding;
    }

    private static function sign(array $scope, #[\SensitiveParameter] string $pair, ?array $header = null): string
    {
        $encode = static fn (string $bytes): string => sodium_bin2base64($bytes, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
        $jcs = new JcsCanonicalizer();
        $payload = ($header === null ? '' : $encode($jcs->canonicalizeValue($header)).'.').$encode($jcs->canonicalizeValue($scope));

        return $payload.'.'.$encode(sodium_crypto_sign_detached($payload, sodium_crypto_sign_secretkey($pair)));
    }
}
