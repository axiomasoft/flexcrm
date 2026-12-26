<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Tests\Unit;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Entitlements\EntitlementDecision;
use FlexChassis\Kernel\Entitlements\TariffGatePort;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\VerticalHost\Application\Actions\IssueSiblingLaunchTokenAction;
use FlexCrm\Modules\VerticalHost\Application\Services\SiblingSsoDelegationService;
use FlexCrm\Modules\VerticalHost\Domain\Contracts\InstalledAppRepository;
use FlexCrm\Modules\VerticalHost\Domain\Entities\AppLifecycleEvent;
use FlexCrm\Modules\VerticalHost\Domain\Entities\InstalledApp;
use FlexCrm\Modules\VerticalHost\Domain\Events\ExternalSessionRevokedV1;
use FlexCrm\Modules\VerticalHost\Domain\ValueObjects\AppCode;
use FlexCrm\Modules\VerticalHost\Domain\ValueObjects\AppLifecycleState;
use FlexCrm\Modules\VerticalHost\Infrastructure\Federation\AiFinaFederatedModule;
use FlexCrm\Modules\VerticalHost\Infrastructure\Federation\SiblingF1ReadOnlyGatewayGuard;
use FlexCrm\Modules\VerticalHost\Infrastructure\Federation\SiblingServerLaunchAdapter;
use FlexCrm\Modules\VerticalHost\Infrastructure\Security\Ed25519SiblingTokenIssuer;
use FlexCrm\Modules\VerticalHost\Infrastructure\Security\ParitoneSiblingConfirmationV1;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Sdk\ValueObjects\UuidV7 as SdkUuidV7;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class SiblingGatewayC16aTest extends TestCase
{
    private const int BASE_UNIX = 1_800_000_000;
    private const string ACCOUNT_ID = '01963a80-7c10-7000-8000-112233445566';
    private const string COMPANY_A = '01963a80-7c10-7000-8000-aabbccddeeff';
    private const string ACTOR_ID = '01963a80-7c10-7000-8000-998877665544';
    private const string ROLE_ID = '01963a80-7c10-7000-8000-000000000010';
    private const string DEAL_UUID = '01963a80-7c10-7000-8000-0000000000da';
    private const string APP_ID = '01960000-0000-7000-8000-000000000333';
    private const string INSTALLATION_ID = 'flex_inst_cloud_01';
    private const string SEAT_ID = '01960000-0000-7000-8000-000000008812';
    private const string POOL_ID = '01960000-0000-7000-8000-000000005099';
    private const string ORIGIN = 'https://crm.example.test';
    private const string HOST = 'crm.example.test';
    private const string CSRF = 'csrf-c16a-valid-token';
    private const string SESSION_ID = 'crm-sess-c16a-active';
    private const string TRACEPARENT = '00-0123456789abcdef0123456789abcdef-0123456789abcdef-01';

    #[Test]
    public function browserGatewayAllowsWindowAndPreviewAndBlocksEverySpoofBeforeC15(): void
    {
        $counters = [
            'live_resolver' => 0,
            'issuer' => 0,
            'keys' => 0,
            'replay' => 0,
            'transport' => 0,
        ];
        /** @var list<array{method: string, target: string, headers: array<string, string>, body: string}> $dispatched */
        $dispatched = [];
        /** @var list<array<string, scalar|null>> $auditLogs */
        $auditLogs = [];
        $now = new DateTimeImmutable('@'.self::BASE_UNIX);
        $now = $now->setTimezone(new DateTimeZone('UTC'));
        $clock = static function () use (&$now): DateTimeImmutable {
            return $now;
        };

        $installed = $this->makeInstalledAiFina($now);
        $epochs = [];
        $jtiStore = [];
        $issuer = Ed25519SiblingTokenIssuer::generateForTesting('kid_c16a');
        $ssoService = $this->makeSsoService($installed, $issuer, $clock, $epochs, $jtiStore);
        $launchAction = new IssueSiblingLaunchTokenAction(
            ssoService: $ssoService,
            seatContextResolver: static fn (OperationContext $ctx): array => [
                'capabilities' => ['aifina.ledger.read'],
                'seat_allocation_id' => self::SEAT_ID,
                'seat_account_id' => $ctx->accountId->value,
                'seat_holder_user_id' => $ctx->actorUserId->value,
                'seat_active_company_id' => self::COMPANY_A,
                'seat_active_role_id' => self::ROLE_ID,
                'seat_expires_at' => gmdate('Y-m-d\TH:i:s\Z', self::BASE_UNIX + 3600),
                'rev_epoch' => 1,
                'role_epoch' => 2,
                'app_seat_epoch' => 6,
                'expected_app_seat_epoch' => 6,
                'expected_policy_epoch' => 4,
                'seat_read_only_over_quota' => false,
                'is_account_owner' => false,
                'entitled_features' => [SiblingSsoDelegationService::FEATURE_AIFINA_FEDERATION],
                'pool_occupancy' => [
                    'pool_id' => self::POOL_ID,
                    'owner_matches' => true,
                    'granted' => '50',
                    'used' => '1',
                    'held' => '0',
                    'active_count' => 1,
                    'available' => '49',
                    'consistent' => true,
                    'active_allocation_ids' => [self::SEAT_ID],
                ],
            ],
            clock: $clock,
        );

        $msg3Seed = str_repeat(chr(17), 32);
        $msg3Pub = sodium_crypto_sign_publickey(sodium_crypto_sign_seed_keypair($msg3Seed));
        $codec = new ParitoneSiblingConfirmationV1();
        /** @var array<string, array{expires_at_ms: int, method: string, target: string}> $replayStore */
        $replayStore = [];

        $guard = new SiblingF1ReadOnlyGatewayGuard(
            allowedOrigins: [self::ORIGIN],
            enabled: true,
            expectedInstallationId: self::INSTALLATION_ID,
            requireHostHeader: true,
        );

        $adapter = new SiblingServerLaunchAdapter(
            launchAction: $launchAction,
            ssoService: $ssoService,
            liveStateResolver: static function () use (&$counters): array {
                ++$counters['live_resolver'];

                return [
                    'active_company_id' => self::COMPANY_A,
                    'active_role_id' => self::ROLE_ID,
                    'installed_app_id' => self::APP_ID,
                    'app_seat_allocation_id' => self::SEAT_ID,
                    'seat_expires_at' => gmdate('Y-m-d\TH:i:s\Z', self::BASE_UNIX + 3600),
                    'assignment_version' => 7,
                    'app_grant_epoch' => 1,
                    'rev_epoch' => 1,
                    'policy_epoch' => 4,
                    'role_epoch' => 2,
                    'app_seat_epoch' => 6,
                    'aifina_policy_epoch' => 7,
                    'mapping_version' => 3,
                ];
            },
            confirmationCodec: $codec,
            f1GatewayGuard: $guard,
            auditLogger: static function (array $row) use (&$auditLogs): void {
                $auditLogs[] = $row;
            },
            clock: $clock,
            confirmationIssuer: static function (array $claims) use (&$counters, $codec, $msg3Seed): string {
                ++$counters['issuer'];

                return $codec->sign($msg3Seed, 'k1', $claims);
            },
            verifyingKeysProvider: static function () use (&$counters, $msg3Pub): array {
                ++$counters['keys'];

                return ['k1' => $msg3Pub];
            },
            replayJournalChecker: static function (string $jti, int $nowMs, string $method, string $target) use (&$counters, &$replayStore): void {
                ++$counters['replay'];
                ParitoneSiblingConfirmationV1::consumeJtiSingleUse($replayStore, $jti, $nowMs, $method, $target);
            },
            httpTransport: static function (string $method, string $target, array $headers, string $body) use (&$counters, &$dispatched): array {
                ++$counters['transport'];
                $dispatched[] = [
                    'method' => $method,
                    'target' => $target,
                    'headers' => $headers,
                    'body' => $body,
                ];

                return ['status' => 200, 'body' => '{"ok":true}'];
            },
            f1DelegatedReadEnabled: true,
        );

        $ctx = $this->makeContext();
        $opened = $adapter->openServerContext($ctx, 'aifina_deal_postings_tab', 'sales.deal:'.self::DEAL_UUID);
        $handle = $opened['context_handle'];

        // Reset counters after openServerContext so we prove 0 C15 calls on every denied browser request.
        $counters = [
            'live_resolver' => 0,
            'issuer' => 0,
            'keys' => 0,
            'replay' => 0,
            'transport' => 0,
        ];

        // 1. Two allowed browser F1 POST reads (window + preview) with standalone cookie & debug headers present on ingress.
        $windowRes = $adapter->executeBrowserF1Read(
            contextHandle: $handle,
            ctx: $ctx,
            method: 'POST',
            path: '/api/v1/seams/sibling/invoice/grid-window',
            headers: $this->validPostHeaders([
                'Host' => self::HOST.':443',
                'Cookie' => 'flexcrm_session=opaque; __Host-af_sess=standalone',
                'Referer' => self::ORIGIN.'/deals/'.self::DEAL_UUID,
                'X-Debug-Header' => 'drop-me',
            ]),
            sessionId: self::SESSION_ID,
            expectedCsrfToken: self::CSRF,
            rawBody: '{"snapshot":"r12","limit":50}',
            installationId: self::INSTALLATION_ID,
        );
        self::assertSame(200, $windowRes['status']);
        self::assertSame('invoice.grid_window', $windowRes['operation']);

        $previewRes = $adapter->executeBrowserF1Read(
            contextHandle: $handle,
            ctx: $ctx,
            method: 'POST',
            path: '/api/v1/seams/sibling/invoice/form-preview',
            headers: $this->validPostHeaders([
                'Cookie' => 'flexcrm_session=opaque; __Host-af_sess=standalone',
                'X-XSRF-Token' => 'drop-xsrf',
            ]),
            sessionId: self::SESSION_ID,
            expectedCsrfToken: self::CSRF,
            rawBody: '{"snapshot":"r12","invoiceId":"doc_184"}',
            installationId: self::INSTALLATION_ID,
        );
        self::assertSame(200, $previewRes['status']);
        self::assertSame('invoice.form_preview', $previewRes['operation']);

        // Confirm outbound transport carried ONLY X-Axioma-Sibling-Token, X-Correlation-Id, Accept, Content-Type.
        self::assertCount(2, $dispatched);
        foreach ($dispatched as $req) {
            $lowerKeys = array_map(strtolower(...), array_keys($req['headers']));
            sort($lowerKeys);
            self::assertSame(['accept', 'content-type', 'x-axioma-sibling-token', 'x-correlation-id'], $lowerKeys);
            $encoded = json_encode($req['headers'], JSON_THROW_ON_ERROR);
            self::assertStringNotContainsString('__Host-af_sess', $encoded);
            self::assertStringNotContainsString('flexcrm_session', $encoded);
            self::assertStringNotContainsString(self::CSRF, $encoded);
        }

        // Snapshot counters before negative matrix.
        $beforeDenied = $counters;

        // 2. Verify every negative case fails BEFORE touching C15 (0 resolver, 0 issuer, 0 keys, 0 replay, 0 transport).
        $gridPath = '/api/v1/seams/sibling/invoice/grid-window';
        $listPath = '/api/v1/seams/sibling/deals/'.self::DEAL_UUID.'/invoices';
        $getHeaders = ['Origin' => self::ORIGIN, 'Host' => self::HOST, 'Sec-Fetch-Site' => 'same-origin'];

        /** @var array<string, array{string, string, array<string, string>, ?string, ?string, int, string}> $denied */
        $denied = [
            // Session & installation
            'missing_session' => ['POST', $gridPath, $this->validPostHeaders(), null, self::INSTALLATION_ID, 401, 'sibling.session_required'],
            'blank_session' => ['POST', $gridPath, $this->validPostHeaders(), '   ', self::INSTALLATION_ID, 401, 'sibling.session_required'],
            'missing_installation' => ['POST', $gridPath, $this->validPostHeaders(), self::SESSION_ID, null, 403, 'sibling.installation_binding_mismatch'],
            'wrong_installation' => ['POST', $gridPath, $this->validPostHeaders(), self::SESSION_ID, 'flex_inst_other_99', 403, 'sibling.installation_binding_mismatch'],

            // Origin & Host & Fetch Metadata
            'foreign_origin' => ['POST', $gridPath, $this->validPostHeaders(['Origin' => 'https://evil.example']), self::SESSION_ID, self::INSTALLATION_ID, 403, 'sibling.origin_forbidden'],
            'null_origin' => ['POST', $gridPath, $this->validPostHeaders(['Origin' => 'null']), self::SESSION_ID, self::INSTALLATION_ID, 403, 'sibling.origin_forbidden'],
            'wildcard_origin' => ['POST', $gridPath, $this->validPostHeaders(['Origin' => '*']), self::SESSION_ID, self::INSTALLATION_ID, 403, 'sibling.origin_forbidden'],
            'origin_trailing_slash' => ['POST', $gridPath, $this->validPostHeaders(['Origin' => self::ORIGIN.'/']), self::SESSION_ID, self::INSTALLATION_ID, 403, 'sibling.origin_forbidden'],
            'origin_wrong_port' => ['POST', $gridPath, $this->validPostHeaders(['Origin' => self::ORIGIN.':8443']), self::SESSION_ID, self::INSTALLATION_ID, 403, 'sibling.origin_forbidden'],
            'host_mismatch' => ['POST', $gridPath, $this->validPostHeaders(['Host' => 'other-crm.example.test']), self::SESSION_ID, self::INSTALLATION_ID, 403, 'sibling.host_mismatch'],
            'host_wrong_port' => ['POST', $gridPath, $this->validPostHeaders(['Host' => self::HOST.':8443']), self::SESSION_ID, self::INSTALLATION_ID, 403, 'sibling.host_mismatch'],
            'host_missing_when_required' => ['POST', $gridPath, array_diff_key($this->validPostHeaders(), ['Host' => true]), self::SESSION_ID, self::INSTALLATION_ID, 403, 'sibling.host_mismatch'],
            'fetch_cross_site' => ['POST', $gridPath, $this->validPostHeaders(['Sec-Fetch-Site' => 'cross-site']), self::SESSION_ID, self::INSTALLATION_ID, 403, 'sibling.fetch_metadata_denied'],
            'fetch_same_site' => ['POST', $gridPath, $this->validPostHeaders(['Sec-Fetch-Site' => 'same-site']), self::SESSION_ID, self::INSTALLATION_ID, 403, 'sibling.fetch_metadata_denied'],
            'fetch_missing' => ['POST', $gridPath, array_diff_key($this->validPostHeaders(), ['Sec-Fetch-Site' => true]), self::SESSION_ID, self::INSTALLATION_ID, 403, 'sibling.fetch_metadata_denied'],

            // Duplicate case-insensitive headers
            'dup_origin_case' => ['POST', $gridPath, [...$this->validPostHeaders(), 'origin' => 'https://evil.example'], self::SESSION_ID, self::INSTALLATION_ID, 403, 'sibling.duplicate_header_forbidden'],
            'dup_csrf_case' => ['POST', $gridPath, [...$this->validPostHeaders(), 'x-csrf-token' => 'spoof'], self::SESSION_ID, self::INSTALLATION_ID, 403, 'sibling.duplicate_header_forbidden'],
            'dup_host_case' => ['POST', $gridPath, [...$this->validPostHeaders(), 'host' => 'evil.example'], self::SESSION_ID, self::INSTALLATION_ID, 403, 'sibling.duplicate_header_forbidden'],

            // Forwarding & spoofing headers individually
            'hdr_forwarded' => ['POST', $gridPath, [...$this->validPostHeaders(), 'Forwarded' => 'for=127.0.0.1;host=evil.example;proto=https'], self::SESSION_ID, self::INSTALLATION_ID, 403, 'sibling.client_header_forbidden'],
            'hdr_x_forwarded_host' => ['POST', $gridPath, [...$this->validPostHeaders(), 'X-Forwarded-Host' => 'evil.example'], self::SESSION_ID, self::INSTALLATION_ID, 403, 'sibling.client_header_forbidden'],
            'hdr_x_forwarded_proto' => ['POST', $gridPath, [...$this->validPostHeaders(), 'X-Forwarded-Proto' => 'http'], self::SESSION_ID, self::INSTALLATION_ID, 403, 'sibling.client_header_forbidden'],
            'hdr_x_forwarded_port' => ['POST', $gridPath, [...$this->validPostHeaders(), 'X-Forwarded-Port' => '8080'], self::SESSION_ID, self::INSTALLATION_ID, 403, 'sibling.client_header_forbidden'],
            'hdr_x_forwarded_prefix' => ['POST', $gridPath, [...$this->validPostHeaders(), 'X-Forwarded-Prefix' => '/admin'], self::SESSION_ID, self::INSTALLATION_ID, 403, 'sibling.client_header_forbidden'],
            'hdr_x_forwarded_uri' => ['POST', $gridPath, [...$this->validPostHeaders(), 'X-Forwarded-Uri' => '/mcp/v1'], self::SESSION_ID, self::INSTALLATION_ID, 403, 'sibling.client_header_forbidden'],
            'hdr_x_forwarded_scheme' => ['POST', $gridPath, [...$this->validPostHeaders(), 'X-Forwarded-Scheme' => 'http'], self::SESSION_ID, self::INSTALLATION_ID, 403, 'sibling.client_header_forbidden'],
            'hdr_x_forwarded_for' => ['POST', $gridPath, [...$this->validPostHeaders(), 'X-Forwarded-For' => '10.0.0.1'], self::SESSION_ID, self::INSTALLATION_ID, 403, 'sibling.client_header_forbidden'],
            'hdr_x_original_host' => ['POST', $gridPath, [...$this->validPostHeaders(), 'X-Original-Host' => 'evil.example'], self::SESSION_ID, self::INSTALLATION_ID, 403, 'sibling.client_header_forbidden'],
            'hdr_x_original_url' => ['POST', $gridPath, [...$this->validPostHeaders(), 'X-Original-URL' => '/mcp/v1'], self::SESSION_ID, self::INSTALLATION_ID, 403, 'sibling.client_header_forbidden'],
            'hdr_x_rewrite_url' => ['POST', $gridPath, [...$this->validPostHeaders(), 'X-Rewrite-URL' => '/mcp/v1'], self::SESSION_ID, self::INSTALLATION_ID, 403, 'sibling.client_header_forbidden'],
            'hdr_x_host' => ['POST', $gridPath, [...$this->validPostHeaders(), 'X-Host' => 'evil.example'], self::SESSION_ID, self::INSTALLATION_ID, 403, 'sibling.client_header_forbidden'],
            'hdr_method_override_1' => ['POST', $gridPath, [...$this->validPostHeaders(), 'X-HTTP-Method-Override' => 'DELETE'], self::SESSION_ID, self::INSTALLATION_ID, 403, 'sibling.client_header_forbidden'],
            'hdr_method_override_2' => ['POST', $gridPath, [...$this->validPostHeaders(), 'X-Method-Override' => 'PUT'], self::SESSION_ID, self::INSTALLATION_ID, 403, 'sibling.client_header_forbidden'],
            'hdr_client_sibling_canonical' => ['POST', $gridPath, [...$this->validPostHeaders(), 'X-Axioma-Sibling-Token' => 'forged'], self::SESSION_ID, self::INSTALLATION_ID, 403, 'sibling.client_header_forbidden'],
            'hdr_client_sibling_alias' => ['POST', $gridPath, [...$this->validPostHeaders(), 'X-Sibling-Token' => 'forged'], self::SESSION_ID, self::INSTALLATION_ID, 403, 'sibling.client_header_forbidden'],
            'hdr_client_sibling_access' => ['POST', $gridPath, [...$this->validPostHeaders(), 'X-Sibling-Access-Token' => 'forged'], self::SESSION_ID, self::INSTALLATION_ID, 403, 'sibling.client_header_forbidden'],
            'hdr_client_sibling_launch' => ['POST', $gridPath, [...$this->validPostHeaders(), 'X-Sibling-Launch-Token' => 'forged'], self::SESSION_ID, self::INSTALLATION_ID, 403, 'sibling.client_header_forbidden'],
            'hdr_authorization' => ['POST', $gridPath, [...$this->validPostHeaders(), 'Authorization' => 'Bearer leaked'], self::SESSION_ID, self::INSTALLATION_ID, 403, 'sibling.client_header_forbidden'],
            'hdr_proxy_authorization' => ['POST', $gridPath, [...$this->validPostHeaders(), 'Proxy-Authorization' => 'Basic abc'], self::SESSION_ID, self::INSTALLATION_ID, 403, 'sibling.client_header_forbidden'],
            'hdr_spoof_installation_id' => ['POST', $gridPath, [...$this->validPostHeaders(), 'X-Flex-Installation-Id' => self::INSTALLATION_ID], self::SESSION_ID, self::INSTALLATION_ID, 403, 'sibling.client_header_forbidden'],
            'hdr_crlf_injection' => ['POST', $gridPath, [...$this->validPostHeaders(), 'X-Correlation-Id' => "ok\r\nX-Injected: 1"], self::SESSION_ID, self::INSTALLATION_ID, 403, 'sibling.client_header_forbidden'],

            // CSRF
            'csrf_missing' => ['POST', $gridPath, array_diff_key($this->validPostHeaders(), ['X-CSRF-Token' => true]), self::SESSION_ID, self::INSTALLATION_ID, 403, 'sibling.csrf_invalid'],
            'csrf_wrong' => ['POST', $gridPath, $this->validPostHeaders(['X-CSRF-Token' => 'wrong']), self::SESSION_ID, self::INSTALLATION_ID, 403, 'sibling.csrf_invalid'],

            // Methods & routes & MCP & path smuggling
            'ordinary_sibling_post' => ['POST', '/api/v1/org/current', $this->validPostHeaders(), self::SESSION_ID, self::INSTALLATION_ID, 403, 'sibling.f1_write_forbidden'],
            'post_create_on_list_path' => ['POST', $listPath, $this->validPostHeaders(), self::SESSION_ID, self::INSTALLATION_ID, 403, 'sibling.f1_write_forbidden'],
            'mcp_post' => ['POST', '/mcp/v1', $this->validPostHeaders(), self::SESSION_ID, self::INSTALLATION_ID, 403, 'sibling.f1_mcp_forbidden'],
            'mcp_get' => ['GET', '/mcp/v1', $getHeaders, self::SESSION_ID, self::INSTALLATION_ID, 403, 'sibling.f1_mcp_forbidden'],
            'mcp_subpath' => ['GET', '/mcp/v1/tools', $getHeaders, self::SESSION_ID, self::INSTALLATION_ID, 403, 'sibling.f1_mcp_forbidden'],
            'method_put' => ['PUT', $listPath, $getHeaders, self::SESSION_ID, self::INSTALLATION_ID, 403, 'sibling.f1_write_forbidden'],
            'method_delete' => ['DELETE', $listPath, $getHeaders, self::SESSION_ID, self::INSTALLATION_ID, 403, 'sibling.f1_write_forbidden'],
            'method_head' => ['HEAD', $listPath, $getHeaders, self::SESSION_ID, self::INSTALLATION_ID, 403, 'sibling.f1_write_forbidden'],
            'double_encoded_traversal' => ['GET', '/api/v1/seams/sibling/deals/'.self::DEAL_UUID.'/invoices/%252e%252e', $getHeaders, self::SESSION_ID, self::INSTALLATION_ID, 403, 'sibling.route_forbidden'],
            'query_inside_path' => ['GET', $listPath.'?limit=5', $getHeaders, self::SESSION_ID, self::INSTALLATION_ID, 403, 'sibling.route_forbidden'],
        ];

        foreach ($denied as $name => [$method, $path, $headers, $sessionId, $installId, $expectedStatus, $expectedCode]) {
            try {
                $_ = $adapter->executeBrowserF1Read($handle, $ctx, $method, $path, $headers, $sessionId, self::CSRF, '', $installId);
                self::fail(sprintf('C16a denied case "%s" unexpectedly succeeded.', $name));
            } catch (DomainProblem $e) {
                self::assertSame($expectedStatus, $e->httpStatus(), sprintf('Case "%s" status mismatch (%s).', $name, $e->errorCode));
                self::assertSame($expectedCode, $e->errorCode, sprintf('Case "%s" code mismatch.', $name));
            }
        }

        // ZERO additional calls to C15 or upstream across ALL 50 denied cases!
        self::assertSame($beforeDenied, $counters, 'Denied browser requests must produce zero C15/external calls.');
        self::assertSame(1, $adapter->activeContextCount(), 'Denied browser requests must not corrupt active server context/links.');

        // 3. Reload after restoring session works with identical scope, versions, and preserved links.
        $reloaded = $adapter->executeBrowserF1Read(
            contextHandle: $handle,
            ctx: $ctx,
            method: 'GET',
            path: $listPath,
            headers: $getHeaders,
            sessionId: 'crm-sess-c16a-restored',
            expectedCsrfToken: self::CSRF,
            installationId: self::INSTALLATION_ID,
            queryString: 'limit=50',
        );
        self::assertSame(200, $reloaded['status']);
        self::assertSame('deals.invoices.list', $reloaded['operation']);
        self::assertSame($listPath.'?limit=50', $reloaded['target']);
        self::assertSame(4, $reloaded['versions']['crm_policy_epoch']);
        self::assertSame(7, $reloaded['versions']['aifina_policy_epoch']);
        self::assertSame(3, $reloaded['versions']['mapping_version']);
        self::assertSame(6, $reloaded['versions']['app_seat_epoch']);
        self::assertSame(7, $reloaded['versions']['assignment_version']);

        // 4. Outbound strict allowlist check directly on guard (drops Cookie, Cookie2, Set-Cookie, X-Session-Id, Referer).
        $validated = $guard->authorizeBeforeForward(
            'POST',
            $gridPath,
            $this->validPostHeaders([
                'Cookie' => 'flexcrm_session=s; __Host-af_sess=af',
                'Cookie2' => '$Version=1',
                'Set-Cookie' => 'evil=1',
                'Referer' => self::ORIGIN.'/deals/1',
                'X-Session-Id' => 'sess-leak',
                'Accept' => 'application/json',
                'Content-Type' => 'application/json',
                'X-Correlation-Id' => 'corr-123',
            ]),
            self::SESSION_ID,
            self::CSRF,
            self::INSTALLATION_ID,
        );
        $allowedOut = array_map(strtolower(...), array_keys($validated['forwarded_headers']));
        sort($allowedOut);
        self::assertSame(['accept', 'content-type', 'x-correlation-id'], $allowedOut);

        // 5. Rollback check: disabled guard returns 503 with zero external calls and preserves context.
        $disabledGuard = new SiblingF1ReadOnlyGatewayGuard([self::ORIGIN], enabled: false, expectedInstallationId: self::INSTALLATION_ID, requireHostHeader: true);
        $beforeRollback = $counters;
        try {
            $_ = $disabledGuard->authorizeBeforeForward('POST', $gridPath, $this->validPostHeaders(), self::SESSION_ID, self::CSRF, self::INSTALLATION_ID);
            self::fail('Disabled guard must fail closed with 503.');
        } catch (DomainProblem $e) {
            self::assertSame(503, $e->httpStatus());
            self::assertSame('sibling.f1_profile_disabled', $e->errorCode);
        }
        self::assertSame($beforeRollback, $counters);

        // 6. Unconfigured installation binding rejects supplied installation ID.
        $unboundGuard = new SiblingF1ReadOnlyGatewayGuard([self::ORIGIN], enabled: true);
        try {
            $_ = $unboundGuard->authorizeBeforeForward('GET', $listPath, $getHeaders, self::SESSION_ID, self::CSRF, self::INSTALLATION_ID);
            self::fail('Guard without expectedInstallationId must reject supplied installation ID.');
        } catch (DomainProblem $e) {
            self::assertSame(403, $e->httpStatus());
            self::assertSame('sibling.installation_binding_mismatch', $e->errorCode);
        }

        // 7. Logs never contain session IDs, CSRF tokens, or standalone cookies.
        self::assertNotEmpty($auditLogs);
        $serializedLogs = json_encode($auditLogs, JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString(self::SESSION_ID, $serializedLogs);
        self::assertStringNotContainsString(self::CSRF, $serializedLogs);
        self::assertStringNotContainsString('__Host-af_sess', $serializedLogs);
    }

    /**
     * @param array<string, string> $overrides
     * @return array<string, string>
     */
    private function validPostHeaders(array $overrides = []): array
    {
        return [
            'Origin' => self::ORIGIN,
            'Host' => self::HOST,
            'Sec-Fetch-Site' => 'same-origin',
            'X-CSRF-Token' => self::CSRF,
            ...$overrides,
        ];
    }

    /**
     * @param array<string, int> $epochs
     * @param array<string, string> $jtiStore
     */
    private function makeSsoService(
        InstalledApp $app,
        Ed25519SiblingTokenIssuer $issuer,
        Closure $clock,
        array &$epochs,
        array &$jtiStore,
    ): SiblingSsoDelegationService {
        $repo = new readonly class($app) implements InstalledAppRepository
        {
            public function __construct(private InstalledApp $app) {}
            public function findBySlug(string $accountId, string $slug): ?InstalledApp
            {
                return ($this->app->accountId === $accountId && $this->app->slug === $slug) ? $this->app : null;
            }
            public function findByAppCode(string $accountId, string $appCode): ?InstalledApp
            {
                return ($this->app->accountId === $accountId && $this->app->appCode->value === $appCode) ? $this->app : null;
            }
            public function listForAccount(string $accountId): array
            {
                return $this->app->accountId === $accountId ? [$this->app] : [];
            }
            public function save(InstalledApp $app): void {}
            public function appendLifecycleEvent(AppLifecycleEvent $event): void {}
        };

        $tariffGate = new readonly class implements TariffGatePort
        {
            public function withinRequest(Closure $work): mixed { return $work($this); }
            public function hasFeature(string $accountId, string $featureKey, bool $write = false, int $minimumEpoch = 1): bool { return true; }
            public function requireFeature(string $accountId, string $featureKey, bool $write = false, int $minimumEpoch = 1): EntitlementDecision
            {
                return new EntitlementDecision($minimumEpoch, false, null);
            }
            public function limitFor(string $accountId, string $quotaKey, bool $write = false, int $minimumEpoch = 1, bool $localEntityCap = false): ?string { return null; }
        };

        return new SiblingSsoDelegationService(
            installedApps: $repo,
            tokenIssuer: $issuer,
            tariffGate: $tariffGate,
            grantEpochReader: static function (string $key) use (&$epochs): int {
                return $epochs[$key] ?? 1;
            },
            grantEpochIncrementer: static function (string $key) use (&$epochs): int {
                $next = ($epochs[$key] ?? 1) + 1;
                $epochs[$key] = $next;

                return $next;
            },
            launchJtiStore: static function (string $key, string $nonce) use (&$jtiStore): void {
                $jtiStore[$key] = $nonce;
            },
            launchJtiAtomicConsumer: static function (string $key) use (&$jtiStore): ?string {
                if (! isset($jtiStore[$key])) {
                    return null;
                }
                $val = $jtiStore[$key];
                unset($jtiStore[$key]);

                return $val;
            },
            revocationWebhookSender: static fn (ExternalSessionRevokedV1 $ev): array => [
                'delivery_id' => 'msg_'.$ev->eventId,
                'delivered' => true,
            ],
            clock: $clock,
        );
    }

    private function makeInstalledAiFina(DateTimeImmutable $now): InstalledApp
    {
        return new InstalledApp(
            id: self::APP_ID,
            accountId: self::ACCOUNT_ID,
            appCode: AppCode::fromString('axiomasoft.aifina'),
            slug: 'aifina',
            deliveryTier: 'external_app',
            trustTier: 'first_party_sibling',
            tariffSlot: 'app:accounting',
            companionExternalSlot: null,
            lifecycleState: AppLifecycleState::Active,
            installedVersion: '2.4.0',
            seedChecksumSha256: str_repeat('b', 64),
            manifestSnapshot: (new AiFinaFederatedModule())->readManifestJson(),
            installedBy: '01960000-0000-7000-8000-000000000001',
            installedAt: $now,
            updatedAt: $now,
        );
    }

    private function makeContext(): OperationContext
    {
        return new OperationContext(
            accountId: SdkUuidV7::fromString(self::ACCOUNT_ID),
            activeCompanyId: SdkUuidV7::fromString(self::COMPANY_A),
            companyMode: 'single',
            visibleCompanyIds: [self::COMPANY_A],
            actorUserId: SdkUuidV7::fromString(self::ACTOR_ID),
            activeRoleId: SdkUuidV7::fromString(self::ROLE_ID),
            orgScopeLtree: 'root.a',
            licensedAppSlots: ['plan:base', 'app:accounting'],
            policyEpoch: 4,
            operationId: SdkUuidV7::fromString(UuidV7::generate()),
            idempotencyKey: 'idem-'.UuidV7::generate(),
            traceparent: self::TRACEPARENT,
            deadlineMonotonicNs: 90_000_000_000,
            channel: 'rest',
        );
    }
}
