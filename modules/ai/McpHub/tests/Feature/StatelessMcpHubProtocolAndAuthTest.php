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
use FlexCrm\Modules\McpHub\Presentation\McpStreamableHttpController;
use FlexCrm\Modules\McpHub\Presentation\OAuthProtectedResourceMetadataController;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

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
    '/modules/ai/McpHub/src/Contracts/ToolRiskClass.php',
    '/modules/ai/McpHub/src/Contracts/ToolDescriptor.php',
    '/modules/ai/McpHub/src/Domain/Context/FlexMcpScopeContext.php',
    '/modules/ai/McpHub/src/Application/Services/ToolSchemaValidator.php',
    '/modules/ai/McpHub/src/Application/Services/CanonicalToolRegistry.php',
    '/modules/ai/McpHub/src/Application/Services/DynamicToolsetCatalog.php',
    '/modules/ai/McpHub/src/Application/Services/WireOperationMcpExecutor.php',
    '/modules/ai/McpHub/src/Infrastructure/StrictJsonLexicalGuard.php',
    '/modules/ai/McpHub/src/Infrastructure/McpEnvelopeContext.php',
    '/modules/ai/McpHub/src/Infrastructure/FlexMcpScopeAuthenticator.php',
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

    private function makeAssertion(): string
    {
        $claims = [
            'kid' => 'central-v1',
            'aud' => 'https://ai.flexcrm.ru/mcp',
            'exp' => self::FIXED_NOW + 300,
            'account_id' => '01950000-0000-7000-8000-000000000001',
            'company_id' => '01950000-0000-7000-8000-000000000002',
            'actor_id' => '01950000-0000-7000-8000-000000000003',
            'active_role_id' => '01950000-0000-7000-8000-000000000004',
            'account_tariff_slots' => ['plan:base'],
            'account_tariff_features' => ['ai.mcp.enabled', 'ai.rag.enabled', 'office_ai.core.enabled'],
            'active_role_capabilities' => ['ai.mcp.discover', 'knowledge.chunk.view', 'office_ai.session.use'],
            'rev_epoch' => 1,
        ];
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
