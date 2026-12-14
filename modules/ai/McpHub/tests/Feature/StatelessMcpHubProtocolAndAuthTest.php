<?php

declare(strict_types=1);

namespace FlexCrm\Modules\McpHub\Tests\Feature;

use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexCrm\Modules\McpHub\Application\Services\CanonicalToolRegistry;
use FlexCrm\Modules\McpHub\Application\Services\DynamicToolsetCatalog;
use FlexCrm\Modules\McpHub\Application\Services\ToolSchemaValidator;
use FlexCrm\Modules\McpHub\Application\Services\WireOperationMcpExecutor;
use FlexCrm\Modules\McpHub\Contracts\CanonicalJson;
use FlexCrm\Modules\McpHub\Infrastructure\FlexMcpScopeAuthenticator;
use FlexCrm\Modules\McpHub\Infrastructure\Repositories\PublishedToolCatalog;
use FlexCrm\Modules\McpHub\Presentation\McpStreamableHttpController;
use FlexCrm\Modules\McpHub\Presentation\OAuthProtectedResourceMetadataController;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

$repoRoot = dirname(__DIR__, 5);
foreach ([
    '/packages/kernel/src/Json/JsonObject.php',
    '/packages/kernel/src/Json/DuplicateJsonKeyException.php',
    '/packages/kernel/src/Json/StreamingJsonLexer.php',
    '/packages/kernel/src/Json/JcsCanonicalizer.php',
    '/packages/kernel/src/Problem/ProblemCategory.php',
    '/packages/kernel/src/Problem/FieldViolation.php',
    '/packages/kernel/src/Problem/DomainProblem.php',
    '/packages/sdk/src/Attributes/HttpMethod.php',
    '/packages/sdk/src/Attributes/HitlPolicy.php',
    '/packages/sdk/src/Attributes/IdempotencyPolicy.php',
    '/packages/sdk/src/Attributes/Operation.php',
    '/modules/ai/McpHub/src/Contracts/CanonicalJson.php',
    '/modules/ai/McpHub/src/Contracts/McpFailure.php',
    '/modules/ai/McpHub/src/Contracts/McpToolContributor.php',
    '/modules/ai/McpHub/src/Contracts/ToolRiskClass.php',
    '/modules/ai/McpHub/src/Contracts/ToolDescriptor.php',
    '/modules/ai/McpHub/src/Domain/Context/FlexMcpScopeContext.php',
    '/modules/ai/McpHub/src/Infrastructure/RecursiveBoundarySchemaValidator.php',
    '/modules/ai/McpHub/src/Application/Services/ToolSchemaValidator.php',
    '/modules/ai/McpHub/src/Application/Services/CanonicalToolRegistry.php',
    '/modules/ai/McpHub/src/Application/Services/DynamicToolsetCatalog.php',
    '/modules/ai/McpHub/src/Application/Services/WireOperationMcpExecutor.php',
    '/modules/ai/McpHub/src/Infrastructure/StrictJsonLexicalGuard.php',
    '/modules/ai/McpHub/src/Infrastructure/McpEnvelopeContext.php',
    '/modules/ai/McpHub/src/Infrastructure/FlexMcpScopeAuthenticator.php',
    '/modules/ai/McpHub/src/Infrastructure/Repositories/PublishedToolCatalog.php',
    '/modules/ai/McpHub/src/Presentation/OAuthProtectedResourceMetadataController.php',
    '/modules/ai/McpHub/src/Presentation/McpStreamableHttpController.php',
] as $relPath) {
    if (is_file($repoRoot.$relPath)) {
        require_once $repoRoot.$relPath;
    }
}

final class StatelessMcpHubProtocolAndAuthTest extends TestCase
{
    private const int FIXED_NOW = 1_796_370_000;

    private string $centralSecretKey;
    private string $centralPublicKey;
    private string $oauthSecretKey;
    private string $oauthPublicKey;

    protected function setUp(): void
    {
        parent::setUp();

        $centralKeypair = sodium_crypto_sign_keypair();
        $this->centralSecretKey = sodium_crypto_sign_secretkey($centralKeypair);
        $this->centralPublicKey = sodium_crypto_sign_publickey($centralKeypair);

        $oauthKeypair = sodium_crypto_sign_keypair();
        $this->oauthSecretKey = sodium_crypto_sign_secretkey($oauthKeypair);
        $this->oauthPublicKey = sodium_crypto_sign_publickey($oauthKeypair);
    }

    #[Test]
    public function servesRfc9728ProtectedResourceMetadataAndRejectsGetMcpWith405(): void
    {
        $routesFile = dirname(__DIR__, 5).'/apps/ai/routes/api.php';
        self::assertFileExists($routesFile);
        $routesSource = (string) file_get_contents($routesFile);
        self::assertStringContainsString("'/.well-known/oauth-protected-resource'", $routesSource);
        self::assertStringContainsString("'/mcp'", $routesSource);
        self::assertStringContainsString('rejectGetWith405', $routesSource);

        $metaController = new OAuthProtectedResourceMetadataController();
        $meta = $metaController->metadata();
        self::assertSame('https://ai.flexcrm.ru/mcp', $meta['resource']);
        self::assertSame(['header'], $meta['bearer_methods_supported']);
        self::assertNotEmpty($meta['authorization_servers']);
        self::assertNotEmpty($meta['scopes_supported']);

        $controller = $this->makeController();
        $getResp = $controller->rejectGetWith405();
        self::assertSame(405, $getResp->getStatusCode());
        self::assertSame('POST', $getResp->headers->get('Allow'));
    }

    #[Test]
    public function handlesAllThreeHandshakeProfilesStatelesslyWithoutCreatingSessionState(): void
    {
        $controller = $this->makeController();
        $assertion = $this->makeAssertion();

        // 1. 2025-11-25 external client: initialize + optional Mcp-Session-Id (ignored for state/authz)
        $resp2025 = $controller->handleRaw(
            requestUri: '/mcp',
            headers: [
                'Origin' => 'https://app.flexcrm.ru',
                'FlexCrm-Assertion' => $assertion,
                'MCP-Protocol-Version' => '2025-11-25',
                'Mcp-Session-Id' => 'client-legacy-session-01',
            ],
            rawBody: json_encode([
                'jsonrpc' => '2.0',
                'id' => 1,
                'method' => 'initialize',
                'params' => ['protocolVersion' => '2025-11-25'],
            ], JSON_THROW_ON_ERROR),
        );
        self::assertSame(200, $resp2025->getStatusCode());
        self::assertNull($resp2025->headers->get('Mcp-Session-Id'));
        $body2025 = json_decode((string) $resp2025->getContent(), true, 64, JSON_THROW_ON_ERROR);
        self::assertSame('2025-11-25', $body2025['result']['protocolVersion']);
        self::assertTrue($body2025['result']['stateless']);

        // 2. 2026-03-26 internal canon (using N-1 alias X-Flex-Assertion + Mcp-Method)
        $resp202603 = $controller->handleRaw(
            requestUri: '/mcp',
            headers: [
                'Origin' => 'https://app.flexcrm.ru',
                'X-Flex-Assertion' => $assertion,
                'MCP-Protocol-Version' => '2026-03-26',
                'Mcp-Method' => 'server/discover',
            ],
            rawBody: json_encode([
                'jsonrpc' => '2.0',
                'id' => 2,
                'method' => 'server/discover',
                'params' => ['_meta' => ['protocolVersion' => '2026-03-26']],
            ], JSON_THROW_ON_ERROR),
        );
        self::assertSame(200, $resp202603->getStatusCode());
        $body202603 = json_decode((string) $resp202603->getContent(), true, 64, JSON_THROW_ON_ERROR);
        self::assertSame('2026-03-26', $body202603['result']['protocolVersion']);
        self::assertCount(8, $body202603['result']['tools']);

        // 3. 2026-07-28 stateless profile: server/discover + _meta.protocolVersion
        $resp202607 = $controller->handleRaw(
            requestUri: '/mcp',
            headers: [
                'Origin' => 'https://app.flexcrm.ru',
                'FlexCrm-Assertion' => $assertion,
            ],
            rawBody: json_encode([
                'jsonrpc' => '2.0',
                'id' => 3,
                'method' => 'server/discover',
                'params' => ['_meta' => ['protocolVersion' => '2026-07-28']],
            ], JSON_THROW_ON_ERROR),
        );
        self::assertSame(200, $resp202607->getStatusCode());
        $body202607 = json_decode((string) $resp202607->getContent(), true, 64, JSON_THROW_ON_ERROR);
        self::assertSame('2026-07-28', $body202607['result']['protocolVersion']);
        self::assertSame('complete', $body202607['result']['resultType']);

        // 2026-07-28 strictly forbids Mcp-Session-Id header
        $rejectedSession = $controller->handleRaw(
            requestUri: '/mcp',
            headers: [
                'Origin' => 'https://app.flexcrm.ru',
                'FlexCrm-Assertion' => $assertion,
                'Mcp-Session-Id' => 'forbidden-session',
            ],
            rawBody: json_encode([
                'jsonrpc' => '2.0',
                'id' => 4,
                'method' => 'server/discover',
                'params' => ['_meta' => ['protocolVersion' => '2026-07-28']],
            ], JSON_THROW_ON_ERROR),
        );
        self::assertSame(400, $rejectedSession->getStatusCode());
        $errBody = json_decode((string) $rejectedSession->getContent(), true, 64, JSON_THROW_ON_ERROR);
        self::assertSame('mcp.session_header_forbidden', $errBody['error_code']);
    }

    #[Test]
    public function blocksDnsRebindingOriginAndQueryAccessTokenInTx0BeforeBodyParsing(): void
    {
        $txLevel = 0;
        $controller = $this->makeController(txLevelRef: $txLevel);

        // Unparseable JSON body proves rejection happens BEFORE body decoding!
        $evilOriginResp = $controller->handleRaw(
            requestUri: '/mcp',
            headers: [
                'Origin' => 'https://evil.example',
                'FlexCrm-Assertion' => $this->makeAssertion(),
            ],
            rawBody: '{not-valid-json',
        );
        self::assertSame(403, $evilOriginResp->getStatusCode());
        $evilData = json_decode((string) $evilOriginResp->getContent(), true, 64, JSON_THROW_ON_ERROR);
        self::assertSame('mcp.origin_forbidden', $evilData['error_code']);

        $queryTokenResp = $controller->handleRaw(
            requestUri: '/mcp?access_token=abc',
            headers: [
                'Origin' => 'https://app.flexcrm.ru',
            ],
            rawBody: '{not-valid-json',
        );
        self::assertSame(401, $queryTokenResp->getStatusCode());
        $queryData = json_decode((string) $queryTokenResp->getContent(), true, 64, JSON_THROW_ON_ERROR);
        self::assertSame('invalid_request', $queryData['code']);

        // S04: Non-zero transaction level fails closed immediately
        $txLevel = 1;
        $txViolationResp = $controller->handleRaw(
            requestUri: '/mcp',
            headers: [
                'Origin' => 'https://app.flexcrm.ru',
                'FlexCrm-Assertion' => $this->makeAssertion(),
            ],
            rawBody: '{"jsonrpc":"2.0","id":1,"method":"tools/list"}',
        );
        self::assertSame(500, $txViolationResp->getStatusCode());
        $txData = json_decode((string) $txViolationResp->getContent(), true, 64, JSON_THROW_ON_ERROR);
        self::assertSame('mcp.tx0_boundary_violation', $txData['error_code']);
    }

    #[Test]
    public function enforcesOAuth21AudienceBindingStepUpWwwAuthenticateAndTenantPatWireVerification(): void
    {
        $patCalls = [];
        $liveRevEpoch = 2;

        $controller = $this->makeController(
            liveRevEpochRef: $liveRevEpoch,
            patVerifier: static function (string $path, string $token) use (&$patCalls): array {
                $patCalls[] = [$path, $token];

                return [
                    'valid' => true,
                    'revoked' => false,
                    'rev_epoch' => 2,
                    'account_id' => '01950000-0000-7000-8000-000000000001',
                    'company_id' => '01950000-0000-7000-8000-000000000002',
                    'actor_id' => '01950000-0000-7000-8000-000000000003',
                    'active_role_id' => '01950000-0000-7000-8000-000000000004',
                    'account_tariff_slots' => ['plan:base'],
                    'account_tariff_features' => ['ai.mcp.enabled', 'ai.rag.enabled', 'office_ai.core.enabled'],
                    'active_role_capabilities' => ['ai.mcp.discover', 'knowledge.chunk.view', 'office_ai.session.use'],
                ];
            },
        );

        // 1. OAuth 2.1 JWT with wrong audience (Token Passthrough attempt) -> 401 + WWW-Authenticate
        $wrongAudJwt = $this->makeOAuthJwt(aud: 'https://crm.flexcrm.ru/api', scope: 'mcp:tools', revEpoch: 2);
        $wrongAudResp = $controller->handleRaw(
            requestUri: '/mcp',
            headers: [
                'Origin' => 'https://app.flexcrm.ru',
                'Authorization' => 'Bearer '.$wrongAudJwt,
            ],
            rawBody: '{"jsonrpc":"2.0","id":10,"method":"tools/list"}',
        );
        self::assertSame(401, $wrongAudResp->getStatusCode());
        $wwwAuthAud = (string) $wrongAudResp->headers->get('WWW-Authenticate');
        self::assertStringContainsString('Bearer error="insufficient_scope"', $wwwAuthAud);
        self::assertStringContainsString('resource_metadata="https://ai.flexcrm.ru/.well-known/oauth-protected-resource"', $wwwAuthAud);

        // 2. OAuth 2.1 JWT missing required scope -> 403 Step-Up WWW-Authenticate
        $missingScopeJwt = $this->makeOAuthJwt(aud: 'https://ai.flexcrm.ru/mcp', scope: 'profile:read', revEpoch: 2);
        $missingScopeResp = $controller->handleRaw(
            requestUri: '/mcp',
            headers: [
                'Origin' => 'https://app.flexcrm.ru',
                'Authorization' => 'Bearer '.$missingScopeJwt,
            ],
            rawBody: '{"jsonrpc":"2.0","id":11,"method":"tools/list"}',
        );
        self::assertSame(403, $missingScopeResp->getStatusCode());
        $wwwAuthScope = (string) $missingScopeResp->headers->get('WWW-Authenticate');
        self::assertStringContainsString('Bearer error="insufficient_scope"', $wwwAuthScope);
        self::assertStringContainsString('scope="mcp:tools"', $wwwAuthScope);
        self::assertStringContainsString('resource_metadata="https://ai.flexcrm.ru/.well-known/oauth-protected-resource"', $wwwAuthScope);

        // 3. Valid OAuth 2.1 JWT -> 200
        $validJwt = $this->makeOAuthJwt(aud: 'https://ai.flexcrm.ru/mcp', scope: 'mcp:tools', revEpoch: 2);
        $okJwtResp = $controller->handleRaw(
            requestUri: '/mcp',
            headers: [
                'Origin' => 'https://app.flexcrm.ru',
                'Authorization' => 'Bearer '.$validJwt,
            ],
            rawBody: '{"jsonrpc":"2.0","id":12,"method":"tools/list"}',
        );
        self::assertSame(200, $okJwtResp->getStatusCode());

        // 4. Tenant PAT fpat_v1_* verified via Wire /internal/v1/identity/tokens/verify-pat -> 200, then revoked when Redis rev_epoch increments
        $patToken = 'fpat_v1_0123456789abcdef0123456789abcdef';
        $okPatResp = $controller->handleRaw(
            requestUri: '/mcp',
            headers: [
                'Origin' => 'https://app.flexcrm.ru',
                'Authorization' => 'Bearer '.$patToken,
            ],
            rawBody: '{"jsonrpc":"2.0","id":13,"method":"tools/list"}',
        );
        self::assertSame(200, $okPatResp->getStatusCode());
        self::assertSame([['/internal/v1/identity/tokens/verify-pat', $patToken]], $patCalls);

        $liveRevEpoch = 3;
        $revokedPatResp = $controller->handleRaw(
            requestUri: '/mcp',
            headers: [
                'Origin' => 'https://app.flexcrm.ru',
                'Authorization' => 'Bearer '.$patToken,
            ],
            rawBody: '{"jsonrpc":"2.0","id":14,"method":"tools/list"}',
        );
        self::assertSame(401, $revokedPatResp->getStatusCode());
    }

    #[Test]
    public function rejectsDuplicateJsonKeysNestedBoundaryFieldsAndFloatsOverHttpPostMcp(): void
    {
        $controller = $this->makeController();
        $headers = [
            'Origin' => 'https://app.flexcrm.ru',
            'FlexCrm-Assertion' => $this->makeAssertion(),
        ];

        $dupResp = $controller->handleRaw(
            requestUri: '/mcp',
            headers: $headers,
            rawBody: '{"jsonrpc":"2.0","id":1,"method":"tools/list","a":1,"a":2}',
        );
        self::assertSame(400, $dupResp->getStatusCode());
        $dupBody = json_decode((string) $dupResp->getContent(), true, 64, JSON_THROW_ON_ERROR);
        self::assertSame('mcp.duplicate_json_key', $dupBody['error_code']);

        $boundaryResp = $controller->handleRaw(
            requestUri: '/mcp',
            headers: $headers,
            rawBody: json_encode([
                'jsonrpc' => '2.0',
                'id' => 2,
                'method' => 'tools/call',
                'params' => [
                    'name' => 'mcp_discover_tools',
                    'arguments' => [
                        'query' => 'deals',
                        'nested' => ['company_id' => '01950000-0000-7000-8000-000000000099'],
                    ],
                ],
            ], JSON_THROW_ON_ERROR),
        );
        self::assertSame(422, $boundaryResp->getStatusCode());
        $boundaryBody = json_decode((string) $boundaryResp->getContent(), true, 64, JSON_THROW_ON_ERROR);
        self::assertSame('mcp.boundary_argument_forbidden', $boundaryBody['error_code']);

        $floatResp = $controller->handleRaw(
            requestUri: '/mcp',
            headers: $headers,
            rawBody: '{"jsonrpc":"2.0","id":3,"method":"tools/call","params":{"name":"mcp_discover_tools","arguments":{"query":"deals","score":12.34}}}',
        );
        self::assertSame(422, $floatResp->getStatusCode());
        $floatBody = json_decode((string) $floatResp->getContent(), true, 64, JSON_THROW_ON_ERROR);
        self::assertSame('mcp.float_argument_forbidden', $floatBody['error_code']);
    }

    #[Test]
    public function enforcesFourEpochRevocationHostScopeHashEntitlementSnapshotAndCatalogModeHeadersOverHttpPostMcp(): void
    {
        $liveEpochs = ['pol' => 1, 'rev' => 1, 'rol' => 1, 'seat' => 1];
        /** @var ?array<string, mixed> $liveSnapshot */
        $liveSnapshot = null;

        $controller = $this->makeControllerWithHooks(
            liveEpochsRef: $liveEpochs,
            liveSnapshotRef: $liveSnapshot,
        );

        // 1. Default catalog mode returns 8 pinned tools; FlexCrm-Mcp-Catalog-Mode / X-Mcp-Catalog-Mode: full returns full catalog
        $pinnedResp = $controller->handleRaw(
            requestUri: '/mcp',
            headers: [
                'Origin' => 'https://app.flexcrm.ru',
                'FlexCrm-Assertion' => $this->makeAssertion(withFullEpochs: true),
            ],
            rawBody: '{"jsonrpc":"2.0","id":20,"method":"tools/list"}',
        );
        self::assertSame(200, $pinnedResp->getStatusCode());
        $pinnedBody = json_decode((string) $pinnedResp->getContent(), true, 64, JSON_THROW_ON_ERROR);
        self::assertCount(8, $pinnedBody['result']['tools']);

        $fullResp = $controller->handleRaw(
            requestUri: '/mcp',
            headers: [
                'Origin' => 'https://app.flexcrm.ru',
                'FlexCrm-Assertion' => $this->makeAssertion(withFullEpochs: true, includeAccountingClaims: true),
                'FlexCrm-Mcp-Catalog-Mode' => 'full',
            ],
            rawBody: '{"jsonrpc":"2.0","id":21,"method":"tools/list"}',
        );
        self::assertSame(200, $fullResp->getStatusCode());
        $fullBody = json_decode((string) $fullResp->getContent(), true, 64, JSON_THROW_ON_ERROR);
        self::assertCount(16, $fullBody['result']['tools']);

        $legacyFullResp = $controller->handleRaw(
            requestUri: '/mcp',
            headers: [
                'Origin' => 'https://app.flexcrm.ru',
                'FlexCrm-Assertion' => $this->makeAssertion(withFullEpochs: true, includeAccountingClaims: true),
                'X-Mcp-Catalog-Mode' => 'full',
            ],
            rawBody: '{"jsonrpc":"2.0","id":22,"method":"tools/list"}',
        );
        self::assertSame(200, $legacyFullResp->getStatusCode());
        $legacyFullBody = json_decode((string) $legacyFullResp->getContent(), true, 64, JSON_THROW_ON_ERROR);
        self::assertCount(16, $legacyFullBody['result']['tools']);

        // 2. Mismatched FlexCrm-Host-Scope-Hash or _meta.hostScopeHash -> 409 mcp.scope_epoch_stale
        $badHashHeaderResp = $controller->handleRaw(
            requestUri: '/mcp',
            headers: [
                'Origin' => 'https://app.flexcrm.ru',
                'FlexCrm-Assertion' => $this->makeAssertion(withFullEpochs: true),
                'FlexCrm-Host-Scope-Hash' => str_repeat('0', 64),
            ],
            rawBody: '{"jsonrpc":"2.0","id":23,"method":"tools/list"}',
        );
        self::assertSame(409, $badHashHeaderResp->getStatusCode());
        self::assertSame('mcp.scope_epoch_stale', json_decode((string) $badHashHeaderResp->getContent(), true, 64, JSON_THROW_ON_ERROR)['error_code']);

        $badHashMetaResp = $controller->handleRaw(
            requestUri: '/mcp',
            headers: [
                'Origin' => 'https://app.flexcrm.ru',
                'FlexCrm-Assertion' => $this->makeAssertion(withFullEpochs: true),
            ],
            rawBody: json_encode([
                'jsonrpc' => '2.0',
                'id' => 24,
                'method' => 'tools/list',
                'params' => ['_meta' => ['hostScopeHash' => str_repeat('f', 64)]],
            ], JSON_THROW_ON_ERROR),
        );
        self::assertSame(409, $badHashMetaResp->getStatusCode());
        self::assertSame('mcp.scope_epoch_stale', json_decode((string) $badHashMetaResp->getContent(), true, 64, JSON_THROW_ON_ERROR)['error_code']);

        // 3. Bumping policy_epoch, role_epoch, or app_seat_epoch in {authz:<account_id>} invalidates stale credential over POST /mcp
        foreach (['pol', 'rol', 'seat'] as $epochKey) {
            $liveEpochs = ['pol' => 1, 'rev' => 1, 'rol' => 1, 'seat' => 1];
            $liveEpochs[$epochKey] = 2;

            $staleResp = $controller->handleRaw(
                requestUri: '/mcp',
                headers: [
                    'Origin' => 'https://app.flexcrm.ru',
                    'FlexCrm-Assertion' => $this->makeAssertion(withFullEpochs: true),
                ],
                rawBody: '{"jsonrpc":"2.0","id":25,"method":"tools/list"}',
            );
            self::assertSame(409, $staleResp->getStatusCode(), "Expected {$epochKey} bump to reject stale POST /mcp request.");
            $staleBody = json_decode((string) $staleResp->getContent(), true, 64, JSON_THROW_ON_ERROR);
            self::assertSame('mcp.scope_epoch_stale', $staleBody['error_code']);
            self::assertArrayNotHasKey('live_epochs', $staleBody['error']['data'] ?? []);
        }
        $liveEpochs = ['pol' => 1, 'rev' => 1, 'rol' => 1, 'seat' => 1];

        // 4. When {ent:<accountId>} snapshot is present, missing `slots` defaults to `[]` (never falls back to token claims!)
        $liveSnapshot = [
            'snapshot_id' => 'snap_override_empty',
            'status' => 'active',
            'features' => ['ai.mcp.enabled'],
            'user_app_seats' => [],
        ];
        $emptySlotResp = $controller->handleRaw(
            requestUri: '/mcp',
            headers: [
                'Origin' => 'https://app.flexcrm.ru',
                'FlexCrm-Assertion' => $this->makeAssertion(withFullEpochs: true),
            ],
            rawBody: json_encode([
                'jsonrpc' => '2.0',
                'id' => 26,
                'method' => 'tools/call',
                'params' => [
                    'name' => 'mcp_discover_tools',
                    'arguments' => ['query' => 'aifina'],
                ],
            ], JSON_THROW_ON_ERROR),
        );
        self::assertSame(403, $emptySlotResp->getStatusCode());
        self::assertSame('entitlements.tariff_required', json_decode((string) $emptySlotResp->getContent(), true, 64, JSON_THROW_ON_ERROR)['error_code']);

        // 5. Phase-1 HITL tools/call through StatelessMcpServer returns resultType=input_required + inputRequired
        $liveSnapshot = null;
        $hitlResp = $controller->handleRaw(
            requestUri: '/mcp',
            headers: [
                'Origin' => 'https://app.flexcrm.ru',
                'FlexCrm-Assertion' => $this->makeAssertion(withFullEpochs: true, includeAccountingClaims: true),
            ],
            rawBody: json_encode([
                'jsonrpc' => '2.0',
                'id' => 27,
                'method' => 'tools/call',
                'params' => [
                    'name' => 'aifina_create_payment_draft',
                    'arguments' => [
                        'counterparty_ref' => 'cp-42',
                        'amount_minor' => 120_000,
                        'vat_rate_code' => 'VAT_20',
                        'payment_purpose' => 'Invoice #42 payment',
                        'due_date' => '2026-12-10',
                    ],
                ],
            ], JSON_THROW_ON_ERROR),
        );
        self::assertSame(200, $hitlResp->getStatusCode());
        $hitlBody = json_decode((string) $hitlResp->getContent(), true, 64, JSON_THROW_ON_ERROR);
        self::assertSame('input_required', $hitlBody['result']['resultType']);
        self::assertSame('confirmation_gate', $hitlBody['result']['inputRequired']['kind']);
        self::assertStringStartsWith('at1:', (string) $hitlBody['result']['inputRequired']['payload_jcs_hash']);
    }

    #[Test]
    public function rejectsForgedEpochHeadersWhenCredentialOmitsEpochClaimsAndNeverLeaksLiveEpochs(): void
    {
        $liveEpochs = ['pol' => 1, 'rev' => 1, 'rol' => 2, 'seat' => 1];
        /** @var ?array<string, mixed> $liveSnapshot */
        $liveSnapshot = null;

        $controller = $this->makeControllerWithHooks(
            liveEpochsRef: $liveEpochs,
            liveSnapshotRef: $liveSnapshot,
        );

        // 1. Credential omitting role_epoch when live rol=2 MUST be rejected even with forged FlexCrm-Role-Epoch: 2
        $omittedRoleResp = $controller->handleRaw(
            requestUri: '/mcp',
            headers: [
                'Origin' => 'https://app.flexcrm.ru',
                'FlexCrm-Assertion' => $this->makeAssertion(withFullEpochs: false),
                'FlexCrm-Role-Epoch' => '2',
            ],
            rawBody: '{"jsonrpc":"2.0","id":30,"method":"tools/list"}',
        );
        self::assertSame(409, $omittedRoleResp->getStatusCode());
        $omittedRoleBody = json_decode((string) $omittedRoleResp->getContent(), true, 64, JSON_THROW_ON_ERROR);
        self::assertSame('mcp.scope_epoch_stale', $omittedRoleBody['error_code']);
        self::assertArrayNotHasKey('live_epochs', $omittedRoleBody['error']['data'] ?? []);
        self::assertStringNotContainsString('live_epochs', (string) $omittedRoleResp->getContent());

        // Same for OAuth 2.1 JWT omitting role_epoch when live rol=2 + forged FlexCrm-Role-Epoch: 2
        $omittedRoleJwtResp = $controller->handleRaw(
            requestUri: '/mcp',
            headers: [
                'Origin' => 'https://app.flexcrm.ru',
                'Authorization' => 'Bearer '.$this->makeOAuthJwt(aud: 'https://ai.flexcrm.ru/mcp', scope: 'mcp:tools', revEpoch: 1),
                'FlexCrm-Role-Epoch' => '2',
            ],
            rawBody: '{"jsonrpc":"2.0","id":31,"method":"tools/list"}',
        );
        self::assertSame(409, $omittedRoleJwtResp->getStatusCode());
        $omittedRoleJwtBody = json_decode((string) $omittedRoleJwtResp->getContent(), true, 64, JSON_THROW_ON_ERROR);
        self::assertSame('mcp.scope_epoch_stale', $omittedRoleJwtBody['error_code']);
        self::assertArrayNotHasKey('live_epochs', $omittedRoleJwtBody['error']['data'] ?? []);

        // 2. Credential omitting rev_epoch MUST fail closed (401) even with forged FlexCrm-Revocation-Epoch: 999999
        $liveEpochs = ['pol' => 1, 'rev' => 1, 'rol' => 1, 'seat' => 1];
        $omittedRevResp = $controller->handleRaw(
            requestUri: '/mcp',
            headers: [
                'Origin' => 'https://app.flexcrm.ru',
                'FlexCrm-Assertion' => $this->makeAssertion(withFullEpochs: true, includeRevEpoch: false),
                'FlexCrm-Revocation-Epoch' => '999999',
            ],
            rawBody: '{"jsonrpc":"2.0","id":32,"method":"tools/list"}',
        );
        self::assertSame(401, $omittedRevResp->getStatusCode());
        $omittedRevBody = json_decode((string) $omittedRevResp->getContent(), true, 64, JSON_THROW_ON_ERROR);
        self::assertSame('mcp.credential_revoked', $omittedRevBody['error_code']);

        // 3. Headers can ONLY tighten, never loosen: mismatched header against valid claim/live epochs is rejected
        $tightenRoleResp = $controller->handleRaw(
            requestUri: '/mcp',
            headers: [
                'Origin' => 'https://app.flexcrm.ru',
                'FlexCrm-Assertion' => $this->makeAssertion(withFullEpochs: true),
                'FlexCrm-Role-Epoch' => '2',
            ],
            rawBody: '{"jsonrpc":"2.0","id":33,"method":"tools/list"}',
        );
        self::assertSame(409, $tightenRoleResp->getStatusCode());
        self::assertSame('mcp.scope_epoch_stale', json_decode((string) $tightenRoleResp->getContent(), true, 64, JSON_THROW_ON_ERROR)['error_code']);

        $tightenRevResp = $controller->handleRaw(
            requestUri: '/mcp',
            headers: [
                'Origin' => 'https://app.flexcrm.ru',
                'FlexCrm-Assertion' => $this->makeAssertion(withFullEpochs: true),
                'FlexCrm-Revocation-Epoch' => '999999',
            ],
            rawBody: '{"jsonrpc":"2.0","id":34,"method":"tools/list"}',
        );
        self::assertSame(401, $tightenRevResp->getStatusCode());
        self::assertSame('mcp.credential_revoked', json_decode((string) $tightenRevResp->getContent(), true, 64, JSON_THROW_ON_ERROR)['error_code']);
    }

    #[Test]
    public function rejectsAuthenticationWhenLiveAuthzEpochProofIsMissing(): void
    {
        $liveEpochs = [];
        /** @var ?array<string, mixed> $liveSnapshot */
        $liveSnapshot = null;
        $controller = $this->makeControllerWithHooks(
            liveEpochsRef: $liveEpochs,
            liveSnapshotRef: $liveSnapshot,
        );

        $response = $controller->handleRaw(
            requestUri: '/mcp',
            headers: [
                'Origin' => 'https://app.flexcrm.ru',
                'FlexCrm-Assertion' => $this->makeAssertion(withFullEpochs: true),
            ],
            rawBody: '{"jsonrpc":"2.0","id":40,"method":"tools/list"}',
        );

        self::assertSame(409, $response->getStatusCode());
        $body = json_decode((string) $response->getContent(), true, 64, JSON_THROW_ON_ERROR);
        self::assertSame('mcp.scope_epoch_stale', $body['error_code']);
        self::assertSame('pol', $body['error']['data']['missing_epoch'] ?? null);
    }

    #[Test]
    public function publishedToolCatalogVerifiesV2Ed25519SignaturesAndFailsClosedOnTampering(): void
    {
        $root = dirname(__DIR__, 5);
        $jcs = new \FlexChassis\Wire\Jcs\JcsCanonicalizer();

        $validCatalog = new PublishedToolCatalog($root.'/contracts/ai/mcp-tools.json', $jcs);
        $descriptors = iterator_to_array($validCatalog->descriptors());
        self::assertCount(12, $descriptors);

        $legacyCatalog = new PublishedToolCatalog($root.'/contracts/ai/knowledge-mcp-tools.json', $jcs);
        $caughtLegacyArray = false;
        try {
            $legacyCatalog->descriptors();
        } catch (RuntimeException) {
            $caughtLegacyArray = true;
        }
        self::assertTrue($caughtLegacyArray, 'Expected unsigned bare JSON array catalog to fail closed.');

        $tmpDir = sys_get_temp_dir().'/published_catalog_test_'.bin2hex(random_bytes(4));
        mkdir($tmpDir, 0700, true);
        try {
            $base = json_decode((string) file_get_contents($root.'/contracts/ai/mcp-tools.json'), false, 512, JSON_THROW_ON_ERROR);

            // 1. Tampered tool payload with original signature must throw RuntimeException
            $tamperedPayload = json_decode((string) json_encode($base, JSON_THROW_ON_ERROR), false, 512, JSON_THROW_ON_ERROR);
            $tamperedPayload->tools[0]->description .= ' (tampered)';
            $tamperedPayloadPath = $tmpDir.'/tampered-payload.json';
            file_put_contents($tamperedPayloadPath, json_encode($tamperedPayload, JSON_THROW_ON_ERROR));
            $caughtPayload = false;
            try {
                (new PublishedToolCatalog($tamperedPayloadPath, $jcs))->descriptors();
            } catch (RuntimeException) {
                $caughtPayload = true;
            }
            self::assertTrue($caughtPayload, 'Expected tampered v2 catalog payload to fail closed.');

            // 2. Tampered Ed25519 signature must throw RuntimeException
            $tamperedSig = json_decode((string) json_encode($base, JSON_THROW_ON_ERROR), false, 512, JSON_THROW_ON_ERROR);
            $rawSig = base64_decode((string) $tamperedSig->ed25519_signature, true);
            $rawSig[0] = $rawSig[0] ^ "\xff";
            $tamperedSig->ed25519_signature = base64_encode($rawSig);
            $tamperedSigPath = $tmpDir.'/tampered-sig.json';
            file_put_contents($tamperedSigPath, json_encode($tamperedSig, JSON_THROW_ON_ERROR));
            $caughtSig = false;
            try {
                (new PublishedToolCatalog($tamperedSigPath, $jcs))->descriptors();
            } catch (RuntimeException) {
                $caughtSig = true;
            }
            self::assertTrue($caughtSig, 'Expected tampered v2 catalog signature to fail closed.');

            // 3. Untrusted key_id must throw RuntimeException
            $untrustedKey = json_decode((string) json_encode($base, JSON_THROW_ON_ERROR), false, 512, JSON_THROW_ON_ERROR);
            $untrustedKey->ed25519_key_id = 'rogue-key-v99';
            $untrustedKeyPath = $tmpDir.'/untrusted-key.json';
            file_put_contents($untrustedKeyPath, json_encode($untrustedKey, JSON_THROW_ON_ERROR));
            $caughtKey = false;
            try {
                (new PublishedToolCatalog($untrustedKeyPath, $jcs))->descriptors();
            } catch (RuntimeException) {
                $caughtKey = true;
            }
            self::assertTrue($caughtKey, 'Expected untrusted v2 catalog key_id to fail closed.');

            // 4. Non-v2 schema_version must throw RuntimeException
            $wrongVersion = json_decode((string) json_encode($base, JSON_THROW_ON_ERROR), false, 512, JSON_THROW_ON_ERROR);
            $wrongVersion->schema_version = 1;
            $wrongVersionPath = $tmpDir.'/wrong-version.json';
            file_put_contents($wrongVersionPath, json_encode($wrongVersion, JSON_THROW_ON_ERROR));
            $caughtVersion = false;
            try {
                (new PublishedToolCatalog($wrongVersionPath, $jcs))->descriptors();
            } catch (RuntimeException) {
                $caughtVersion = true;
            }
            self::assertTrue($caughtVersion, 'Expected schema_version !== 2 catalog to fail closed.');
        } finally {
            foreach (glob($tmpDir.'/*.json') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($tmpDir);
        }
    }

    #[Test]
    public function deliversSingleCanonicalJcsPayloadForF01WithoutStructuredContentDuplication(): void
    {
        $goldenDealUuid = '01945000-0000-7000-8000-000000000007';
        $goldenOrgId = 'org_01JFX000000000000000000001';
        $goldenCanonicalText = '{"advanceLockApplied":true,"advanceLockRate":"91.80","asOfUtc":"2026-12-14T10:00:00Z","currency":"RUB","dealUuid":"01945000-0000-7000-8000-000000000007","invoicedMinor":"15000000","invoices":[{"docId":"doc_01JFX000000000000000000099","paidMinor":"9000000","status":"partially_paid","totalMinor":"15000000"}],"orgId":"org_01JFX000000000000000000001","outstandingMinor":"6000000","paidMinor":"9000000","schema_version":"aifina.federation.f01_settlement_status.v1","settlementState":"partially_paid"}';
        $goldenRawBody = json_encode((object) [
            'jsonrpc' => '2.0',
            'id' => 1,
            'result' => (object) [
                'structuredContent' => json_decode($goldenCanonicalText, false, 64, JSON_THROW_ON_ERROR),
                'content' => [(object) ['type' => 'text', 'text' => $goldenCanonicalText]],
                'isError' => false,
            ],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        $schemaPath = dirname(__DIR__, 5).'/apps/ai/config/federation/schemas/f01-deal-settlement.v1.schema.json';
        $outputSchema = json_decode((string) file_get_contents($schemaPath), false, 64, JSON_THROW_ON_ERROR);
        $liveDescriptorJson = (new JcsCanonicalizer())->canonicalizeValue((object) [
            '_meta' => (object) [
                'ability' => 'treasury.calendar.read',
                'ai_forbidden' => false,
                'annotations' => (object) [
                    'destructiveHint' => false,
                    'idempotentHint' => true,
                    'openWorldHint' => false,
                    'readOnlyHint' => true,
                ],
                'com.axioma/schemaPin' => 'sha256:e6adf1d68f4777fea030069060fe6992c5764caae20216158598388b3cab603c',
                'dev.agentools/action' => (object) [
                    'confirmation' => 'none',
                    'idempotentCommit' => true,
                    'idempotent_commit' => true,
                    'sideEffect' => 'read',
                    'side_effect' => 'read',
                ],
                'id' => 'F01',
                'tier' => 0,
            ],
            'annotations' => (object) [
                'destructiveHint' => false,
                'idempotentHint' => true,
                'openWorldHint' => false,
                'readOnlyHint' => true,
            ],
            'description' => 'Чтение статуса оплаты счёта, авансов У.Е. `ADVANCE_LOCK` и дебиторки по `dealUuid`',
            'inputSchema' => (object) [
                'additionalProperties' => false,
                'properties' => (object) [
                    'dealUuid' => (object) [
                        'type' => 'string',
                        'x-provenance' => 'llm_free',
                    ],
                ],
                'required' => ['dealUuid'],
                'type' => 'object',
            ],
            'name' => 'aifina_federation_get_deal_settlement_status',
            'outputSchema' => $outputSchema,
            'x-provenance' => 'S03.04',
        ], false);

        $jcs = new class(new JcsCanonicalizer()) implements CanonicalJson {
            public function __construct(private readonly JcsCanonicalizer $inner) {}

            public function canonicalize(string $json, bool $zeroFloat = false): string
            {
                return $this->inner->canonicalize($json, $zeroFloat);
            }
        };

        $registry = new CanonicalToolRegistry(new ToolSchemaValidator(), $jcs);
        $registry->registerCanonicalAiAndAifinaTools();
        $catalog = new DynamicToolsetCatalog($registry);
        $executor = new WireOperationMcpExecutor(
            catalog: $catalog,
            proxymaAifinaInvoker: static fn (): array => [
                'http_status' => 200,
                'raw_body' => $goldenRawBody,
            ],
            rfc8707AudienceTokenIssuer: static fn (): string => 'sibling_jwt:http_f01',
            liveAifinaSchemaProvider: static fn (): string => $liveDescriptorJson,
            proxymaHmacSecret: 'http-f01-hmac-secret-32-bytes-min',
            aifinaTenantOrgResolver: static fn (): string => $goldenOrgId,
            aifinaDealOwnershipChecker: static fn ($scope, string $dealUuid): bool => $dealUuid === $goldenDealUuid,
        );
        $authenticator = new FlexMcpScopeAuthenticator(
            allowedOrigins: ['https://app.flexcrm.ru'],
            centralEd25519PublicKeys: ['central-v1' => $this->centralPublicKey],
            oauthEd25519PublicKeys: ['oauth-v1' => $this->oauthPublicKey],
            redisAuthzEpochReader: static fn (): array => ['pol' => 1, 'rev' => 1, 'rol' => 1, 'seat' => 1],
            clockUnix: static fn (): int => self::FIXED_NOW,
        );

        $controller = new McpStreamableHttpController($authenticator, $catalog, $executor);
        $resp = $controller->handleRaw(
            requestUri: '/mcp',
            headers: [
                'Origin' => 'https://app.flexcrm.ru',
                'FlexCrm-Assertion' => $this->makeAssertion(withFullEpochs: true, includeAccountingClaims: true),
            ],
            rawBody: json_encode([
                'jsonrpc' => '2.0',
                'id' => 99,
                'method' => 'tools/call',
                'params' => [
                    'name' => 'aifina_federation_get_deal_settlement_status',
                    'arguments' => ['dealUuid' => $goldenDealUuid],
                ],
            ], JSON_THROW_ON_ERROR),
        );

        self::assertSame(200, $resp->getStatusCode());
        $body = json_decode((string) $resp->getContent(), true, 64, JSON_THROW_ON_ERROR);
        self::assertSame('complete', $body['result']['resultType']);
        self::assertFalse($body['result']['isError']);
        self::assertArrayNotHasKey('structuredContent', $body['result']);
        self::assertCount(1, $body['result']['content']);
        self::assertSame('text', $body['result']['content'][0]['type']);
        self::assertSame($goldenCanonicalText, $body['result']['content'][0]['text']);

        // M2: Pre-executor HTTP auth delay consuming 600ms of a 500ms budget MUST reject with HTTP 504 ReadOnly -> Unknown (0 descriptor/proxy calls)
        $clockNs = 1_000_000_000;
        $descriptorCalls = 0;
        $proxyCalls = 0;
        $clockFn = static function () use (&$clockNs): int {
            return $clockNs;
        };
        $timedExecutor = new WireOperationMcpExecutor(
            catalog: $catalog,
            proxymaAifinaInvoker: static function () use (&$proxyCalls, $goldenRawBody): array {
                ++$proxyCalls;

                return ['http_status' => 200, 'raw_body' => $goldenRawBody];
            },
            rfc8707AudienceTokenIssuer: static fn (): string => 'sibling_jwt:http_f01_timed',
            liveAifinaSchemaProvider: static function () use (&$descriptorCalls, $liveDescriptorJson): string {
                ++$descriptorCalls;

                return $liveDescriptorJson;
            },
            proxymaHmacSecret: 'http-f01-hmac-secret-32-bytes-min',
            aifinaTenantOrgResolver: static fn (): string => $goldenOrgId,
            aifinaDealOwnershipChecker: static fn ($scope, string $dealUuid): bool => $dealUuid === $goldenDealUuid,
            monotonicClockNs: $clockFn,
        );
        $slowAuthenticator = new FlexMcpScopeAuthenticator(
            allowedOrigins: ['https://app.flexcrm.ru'],
            centralEd25519PublicKeys: ['central-v1' => $this->centralPublicKey],
            oauthEd25519PublicKeys: ['oauth-v1' => $this->oauthPublicKey],
            redisAuthzEpochReader: static function () use (&$clockNs): array {
                $clockNs += 600_000_000; // 600ms consumed before executor dispatch

                return ['pol' => 1, 'rev' => 1, 'rol' => 1, 'seat' => 1];
            },
            clockUnix: static fn (): int => self::FIXED_NOW,
        );
        $timedController = new McpStreamableHttpController(
            authenticator: $slowAuthenticator,
            catalog: $catalog,
            executor: $timedExecutor,
            monotonicClockNs: $clockFn,
        );
        $expiredResp = $timedController->handleRaw(
            requestUri: '/mcp',
            headers: [
                'Origin' => 'https://app.flexcrm.ru',
                'FlexCrm-Assertion' => $this->makeAssertion(withFullEpochs: true, includeAccountingClaims: true),
                'FlexCrm-Deadline-Remaining-Ms' => '500',
            ],
            rawBody: json_encode([
                'jsonrpc' => '2.0',
                'id' => 100,
                'method' => 'tools/call',
                'params' => [
                    'name' => 'aifina_federation_get_deal_settlement_status',
                    'arguments' => ['dealUuid' => $goldenDealUuid],
                ],
            ], JSON_THROW_ON_ERROR),
        );
        self::assertSame(504, $expiredResp->getStatusCode());
        $expiredBody = json_decode((string) $expiredResp->getContent(), true, 64, JSON_THROW_ON_ERROR);
        self::assertSame('aifina.f01_readonly_timeout_unknown', $expiredBody['error_code']);
        self::assertSame('ReadOnly -> Unknown', $expiredBody['error']['data']['outcome_classification'] ?? null);
        self::assertTrue($expiredBody['error']['data']['retryable'] ?? false);
        self::assertSame(0, $descriptorCalls);
        self::assertSame(0, $proxyCalls);
    }

    /**
     * @param array{pol: int, rev: int, rol: int, seat: int} $liveEpochsRef
     * @param ?array<string, mixed> $liveSnapshotRef
     */
    private function makeControllerWithHooks(
        array &$liveEpochsRef,
        ?array &$liveSnapshotRef,
    ): McpStreamableHttpController {
        $jcs = new class(new JcsCanonicalizer()) implements CanonicalJson {
            public function __construct(private readonly JcsCanonicalizer $inner) {}

            public function canonicalize(string $json, bool $zeroFloat = false): string
            {
                return $this->inner->canonicalize($json, $zeroFloat);
            }
        };

        $registry = new CanonicalToolRegistry(new ToolSchemaValidator(), $jcs);
        $registry->registerCanonicalAiAndAifinaTools();

        $catalog = new DynamicToolsetCatalog(
            registry: $registry,
            liveAuthzEpochReader: static function () use (&$liveEpochsRef): array {
                return $liveEpochsRef;
            },
            liveEntitlementReader: static function () use (&$liveSnapshotRef): ?array {
                return $liveSnapshotRef;
            },
        );
        $executor = new WireOperationMcpExecutor($catalog);

        $authenticator = new FlexMcpScopeAuthenticator(
            allowedOrigins: ['https://app.flexcrm.ru', 'https://ai.flexcrm.ru'],
            centralEd25519PublicKeys: ['central-v1' => $this->centralPublicKey],
            oauthEd25519PublicKeys: ['oauth-v1' => $this->oauthPublicKey],
            redisAuthzEpochReader: static function () use (&$liveEpochsRef): array {
                return $liveEpochsRef;
            },
            redisEntitlementSnapshotReader: static function () use (&$liveSnapshotRef): ?array {
                return $liveSnapshotRef;
            },
            clockUnix: static fn (): int => self::FIXED_NOW,
        );

        return new McpStreamableHttpController($authenticator, $catalog, $executor);
    }

    private function makeController(
        int &$txLevelRef = 0,
        int &$liveRevEpochRef = 1,
        ?\Closure $patVerifier = null,
    ): McpStreamableHttpController {
        $jcs = new class(new JcsCanonicalizer()) implements CanonicalJson {
            public function __construct(private readonly JcsCanonicalizer $inner) {}

            public function canonicalize(string $json, bool $zeroFloat = false): string
            {
                return $this->inner->canonicalize($json, $zeroFloat);
            }
        };

        $registry = new CanonicalToolRegistry(new ToolSchemaValidator(), $jcs);
        $registry->registerCanonicalAiAndAifinaTools();

        $catalog = new DynamicToolsetCatalog($registry);
        $executor = new WireOperationMcpExecutor(
            catalog: $catalog,
            transactionLevelProbe: static function () use (&$txLevelRef): int {
                return $txLevelRef;
            },
        );

        $authenticator = new FlexMcpScopeAuthenticator(
            allowedOrigins: ['https://app.flexcrm.ru', 'https://ai.flexcrm.ru'],
            centralEd25519PublicKeys: ['central-v1' => $this->centralPublicKey],
            oauthEd25519PublicKeys: ['oauth-v1' => $this->oauthPublicKey],
            redisAuthzEpochReader: static function () use (&$liveRevEpochRef): array {
                return ['pol' => 1, 'rev' => $liveRevEpochRef, 'rol' => 1, 'seat' => 1];
            },
            patWireVerifier: $patVerifier,
            transactionLevelProbe: static function () use (&$txLevelRef): int {
                return $txLevelRef;
            },
            clockUnix: static fn (): int => self::FIXED_NOW,
        );

        return new McpStreamableHttpController($authenticator, $catalog, $executor);
    }

    private function makeAssertion(
        bool $withFullEpochs = false,
        bool $includeAccountingClaims = false,
        bool $includeRevEpoch = true,
    ): string {
        $slots = $includeAccountingClaims ? ['plan:base', 'app:accounting'] : ['plan:base'];
        $features = $includeAccountingClaims
            ? ['ai.mcp.enabled', 'ai.rag.enabled', 'office_ai.core.enabled', 'aifina.core.enabled', 'aifina.upd.enabled']
            : ['ai.mcp.enabled', 'ai.rag.enabled', 'office_ai.core.enabled'];
        $caps = $includeAccountingClaims
            ? [
                'ai.mcp.discover',
                'knowledge.chunk.view',
                'office_ai.session.use',
                'treasury.calendar.read',
                'aifina.ledger.view',
                'aifina.reconciliation.view',
                'aifina.bank.view',
                'aifina.tax.view',
                'aifina.payment.create',
                'aifina.document.post',
                'aifina.upd.issue',
            ]
            : ['ai.mcp.discover', 'knowledge.chunk.view', 'office_ai.session.use'];
        $seats = $includeAccountingClaims ? ['app:accounting'] : [];

        $claims = [
            'kid' => 'central-v1',
            'aud' => 'https://ai.flexcrm.ru/mcp',
            'exp' => self::FIXED_NOW + 300,
            'account_id' => '01950000-0000-7000-8000-000000000001',
            'company_id' => '01950000-0000-7000-8000-000000000002',
            'actor_id' => '01950000-0000-7000-8000-000000000003',
            'active_role_id' => '01950000-0000-7000-8000-000000000004',
            'account_tariff_slots' => $slots,
            'account_tariff_features' => $features,
            'user_app_seats' => $seats,
            'active_role_capabilities' => $caps,
        ];
        if ($includeRevEpoch) {
            $claims['rev_epoch'] = 1;
        }
        if ($withFullEpochs) {
            $claims['policy_epoch'] = 1;
            $claims['role_epoch'] = 1;
            $claims['app_seat_epoch'] = 1;
        }
        $payloadB64 = self::b64Url(json_encode($claims, JSON_THROW_ON_ERROR));
        $sigB64 = self::b64Url(sodium_crypto_sign_detached($payloadB64, $this->centralSecretKey));

        return $payloadB64.'.'.$sigB64;
    }

    private function makeOAuthJwt(string $aud, string $scope, int $revEpoch = 1): string
    {
        $headerB64 = self::b64Url(json_encode(['alg' => 'EdDSA', 'typ' => 'at+jwt', 'kid' => 'oauth-v1'], JSON_THROW_ON_ERROR));
        $payloadB64 = self::b64Url(json_encode([
            'iss' => 'https://id.flexcrm.ru',
            'aud' => $aud,
            'resource' => $aud,
            'sub' => '01950000-0000-7000-8000-000000000003',
            'exp' => self::FIXED_NOW + 300,
            'scope' => $scope,
            'account_id' => '01950000-0000-7000-8000-000000000001',
            'company_id' => '01950000-0000-7000-8000-000000000002',
            'active_role_id' => '01950000-0000-7000-8000-000000000004',
            'account_tariff_slots' => ['plan:base'],
            'account_tariff_features' => ['ai.mcp.enabled', 'ai.rag.enabled', 'office_ai.core.enabled'],
            'active_role_capabilities' => ['ai.mcp.discover', 'knowledge.chunk.view', 'office_ai.session.use'],
            'rev_epoch' => $revEpoch,
        ], JSON_THROW_ON_ERROR));
        $sigB64 = self::b64Url(sodium_crypto_sign_detached($headerB64.'.'.$payloadB64, $this->oauthSecretKey));

        return $headerB64.'.'.$payloadB64.'.'.$sigB64;
    }

    private static function b64Url(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }
}
