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
use Illuminate\Database\ConnectionInterface;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class SiblingServerLaunchAdapterC15bTest extends TestCase
{
    private const string ACCOUNT_ID = '01960000-0000-7000-8000-000000000042';
    private const string COMPANY_O = '01960000-0000-7000-8000-000000000201';
    private const string COMPANY_B = '01960000-0000-7000-8000-000000000202';
    private const string ACTOR_ID = '01960000-0000-7000-8000-000000000777';
    private const string ROLE_PRIMARY = '01960000-0000-7000-8000-000000000901';
    private const string SEAT_ID = '01960000-0000-7000-8000-000000008812';
    private const string DEAL_UUID = '01960000-0000-7000-8000-000000000555';
    private const string INVOICE_ID = 'doc_01960000000070008000000000000184';
    private const string ORIGIN = 'https://crm.example.test';
    private const string TRACEPARENT = '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01';

    #[Test]
    public function twoReadsReceiveDistinctJtisSameTargetAndZeroLaunchOrOboLeakage(): void
    {
        $now = new DateTimeImmutable('2026-12-16T10:00:00Z', new DateTimeZone('UTC'));
        $installed = $this->makeInstalledAiFina($now);
        $issuer = Ed25519SiblingTokenIssuer::generateForTesting('ed25519:launch-k1');
        $k1Seed = str_repeat(chr(21), 32);
        $k1Pub = sodium_crypto_sign_publickey(sodium_crypto_sign_seed_keypair($k1Seed));
        $activeKeys = ['k1' => $k1Pub];

        $epochs = [];
        $jtiStore = [];
        /** @var array<string, array{expires_at_ms: int, method: string, target: string}> $sharedReplay */
        $sharedReplay = [];
        /** @var list<array<string, scalar|null>> $logs */
        $logs = [];
        $state = new class {
            /** @var list<array{method: string, target: string, headers: array<string, string>, body: string}> */
            public array $capturedRequests = [];
        };

        $capturedLaunchToken = '';
        $capturedNonce = '';
        $capturedOboToken = '';

        $live = $this->defaultLiveState($installed->id);
        $codec = new ParitoneSiblingConfirmationV1();
        $sso = $this->makeSsoService($installed, $issuer, static function () use (&$now): DateTimeImmutable {
            return $now;
        }, $epochs, $jtiStore);
        $issueAction = $this->makeIssueAction($sso, $live, static function () use (&$now): DateTimeImmutable {
            return $now;
        });

        $adapter = new SiblingServerLaunchAdapter(
            launchAction: $issueAction,
            ssoService: $sso,
            liveStateResolver: static function () use (&$live): array {
                /** @var array{active_company_id: string, active_role_id: string, installed_app_id: string, app_seat_allocation_id: string, seat_expires_at: string, assignment_version: int, app_grant_epoch: int, rev_epoch: int, policy_epoch: int, role_epoch: int, app_seat_epoch: int, aifina_policy_epoch: ?int, mapping_version: int} $live */
                return $live;
            },
            confirmationCodec: $codec,
            f1GatewayGuard: new SiblingF1ReadOnlyGatewayGuard([self::ORIGIN], enabled: false),
            redeemInvoker: static function (string $tok, string $aud, string $nonce, string $acc) use ($sso, &$capturedLaunchToken, &$capturedNonce, &$capturedOboToken): array {
                $capturedLaunchToken = $tok;
                $capturedNonce = $nonce;
                $res = $sso->redeemLaunchToken($tok, $aud, $nonce, $acc);
                $capturedOboToken = $res['access_token'];

                return $res;
            },
            auditLogger: static function (array $entry) use (&$logs): void {
                $logs[] = $entry;
            },
            clock: static function () use (&$now): DateTimeImmutable {
                return $now;
            },
            confirmationIssuer: static fn (array $req): string => $codec->sign($k1Seed, 'k1', $req),
            verifyingKeysProvider: static function () use (&$activeKeys): array {
                return $activeKeys;
            },
            replayJournalChecker: static function (string $jti, int $nowMs, string $method, string $target) use (&$sharedReplay): void {
                ParitoneSiblingConfirmationV1::consumeJtiSingleUse($sharedReplay, $jti, $nowMs, $method, $target);
            },
            httpTransport: static function (string $method, string $target, array $headers, string $body) use ($state): array {
                $state->capturedRequests[] = [
                    'method' => $method,
                    'target' => $target,
                    'headers' => $headers,
                    'body' => $body,
                ];

                return ['status' => 200, 'body' => '{"ok":true}'];
            },
            f1DelegatedReadEnabled: false,
        );

        $ctx = $this->makeContext('rest', null, policyEpoch: 4);
        $opened = $adapter->openServerContext($ctx, 'aifina_deal_postings_tab', 'sales.deal:'.self::DEAL_UUID);
        $handle = $opened['context_handle'];

        // Default-disabled F1 delegated read must fail closed with 503.
        self::assertFalse($adapter->isF1DelegatedReadEnabled());
        try {
            $_ = $adapter->executeDelegatedRead($handle, $ctx, 'GET', '/api/v1/seams/sibling/deals/'.self::DEAL_UUID.'/invoices');
            self::fail('Expected disabled F1 delegated read to return 503.');
        } catch (DomainProblem $e) {
            self::assertSame(503, $e->httpStatus());
            self::assertSame('sibling.f1_profile_disabled', $e->errorCode);
        }
        self::assertSame([], $state->capturedRequests);

        // Enable F1 profile and perform two identical reads on the same verified target.
        $adapter->setF1DelegatedReadEnabled(true);
        $target = '/api/v1/seams/sibling/deals/'.self::DEAL_UUID.'/invoices?cursor=r12';
        $read1 = $adapter->executeDelegatedRead($handle, $ctx, 'GET', $target);
        $read2 = $adapter->executeDelegatedRead($handle, $ctx, 'GET', $target);

        self::assertSame(200, $read1['status']);
        self::assertSame(200, $read2['status']);
        self::assertSame('deals.invoices.list', $read1['operation']);
        self::assertSame('deals.invoices.list', $read2['operation']);
        self::assertSame($target, $read1['target']);
        self::assertSame($target, $read2['target']);
        self::assertNotSame($read1['jti'], $read2['jti'], 'Two delegated reads MUST have distinct JTIs.');
        self::assertSame('k1', $read1['kid']);
        self::assertSame($now->getTimestamp() + 45, $read1['confirmation_expires_at_unix']);
        self::assertSame($now->getTimestamp() + 900, $read1['obo_expires_at_unix']);
        self::assertSame(4, $read1['versions']['crm_policy_epoch']);
        self::assertSame(7, $read1['versions']['aifina_policy_epoch']);
        self::assertSame(3, $read1['versions']['mapping_version']);

        // Verify all 6 allowlisted F1 operations match aifina_bridges::sibling::delegated_read_operation exactly.
        $expectedOps = [
            ['GET', '/api/v1/seams/sibling/deals/'.self::DEAL_UUID.'/invoices', 'deals.invoices.list', '', 'application/json'],
            ['GET', '/api/v1/seams/sibling/deals/'.self::DEAL_UUID.'/invoices/'.self::INVOICE_ID, 'deals.invoices.get', '', 'application/json'],
            ['GET', '/api/v1/seams/sibling/deals/'.self::DEAL_UUID.'/invoices/'.self::INVOICE_ID.'/pdf', 'deals.invoices.pdf', '', 'application/pdf'],
            ['GET', '/api/v1/seams/sibling/screens/invoice', 'screens.invoice', '', 'application/json'],
            ['POST', '/api/v1/seams/sibling/invoice/grid-window', 'invoice.grid_window', '{"snapshot":"r12","limit":50}', 'application/json'],
            ['POST', '/api/v1/seams/sibling/invoice/form-preview', 'invoice.form_preview', '{"invoiceId":"'.self::INVOICE_ID.'"}', 'application/json'],
        ];
        foreach ($expectedOps as [$method, $opTarget, $opName, $body, $accept]) {
            $res = $adapter->executeDelegatedRead($handle, $ctx, $method, $opTarget, $body);
            self::assertSame($opName, $res['operation']);
            /** @var list<array{method: string, target: string, headers: array<string, string>, body: string}> $capturedNow */
            $capturedNow = $state->capturedRequests;
            $last = end($capturedNow);
            self::assertIsArray($last);
            self::assertSame($accept, $last['headers']['Accept']);
            self::assertSame($body, $last['body']);
            $decoded = $codec->verify($last['headers']['X-Axioma-Sibling-Token'], $activeKeys, $now->getTimestamp());
            /** @var array<string, mixed> $binding */
            $binding = $decoded['claims']['request_binding'];
            self::assertSame('f1_read_v1', $binding['profile']);
            self::assertSame($method, $binding['method']);
            self::assertSame($opName, $binding['operation']);
            self::assertSame($opTarget, $binding['target']);
            self::assertSame(hash('sha256', $body), $binding['body_sha256']);
            self::assertSame(3, $binding['mapping_version']);
            self::assertSame(7, $binding['assignment_epoch']);
            self::assertSame(self::SEAT_ID, $binding['seat_allocation_id']);
            self::assertSame(6, $binding['seat_epoch']);
            self::assertSame(4, $decoded['sibling_policy_epoch']);
            self::assertSame(7, $decoded['exact_policy_epoch']);
        }

        // Verify zero CRM launch_token, OBO access_token, nonce, Authorization, or Cookie leaked in any request or log.
        $allRequestsJson = json_encode($state->capturedRequests, JSON_THROW_ON_ERROR);
        $allLogsJson = json_encode($logs, JSON_THROW_ON_ERROR);
        foreach ([$capturedLaunchToken, $capturedNonce, $capturedOboToken] as $secret) {
            self::assertNotSame('', $secret);
            self::assertStringNotContainsString($secret, $allRequestsJson);
            self::assertStringNotContainsString($secret, $allLogsJson);
        }
        /** @var list<array{method: string, target: string, headers: array<string, string>, body: string}> $allRequests */
        $allRequests = $state->capturedRequests;
        self::assertNotEmpty($allRequests);
        foreach ($allRequests as $req) {
            $lowerHeaderNames = array_map(static fn (string $k): string => strtolower($k), array_keys($req['headers']));
            self::assertContains('x-axioma-sibling-token', $lowerHeaderNames);
            self::assertNotContains('authorization', $lowerHeaderNames);
            self::assertNotContains('cookie', $lowerHeaderNames);
            self::assertNotContains('x-sibling-token', $lowerHeaderNames);
            self::assertNotContains('x-csrf-token', $lowerHeaderNames);
        }

        // Disallowed write/MCP/traversal routes fail closed with 403 before issuer or transport.
        $beforeCount = count($state->capturedRequests);
        $blockedTargets = [
            ['POST', '/api/v1/seams/sibling/deals/'.self::DEAL_UUID.'/invoices'],
            ['DELETE', '/api/v1/seams/sibling/deals/'.self::DEAL_UUID.'/invoices/'.self::INVOICE_ID],
            ['POST', '/mcp/v1'],
            ['GET', '/api/v1/org/current'],
            ['GET', '/api/v1/seams/sibling/deals/'.self::DEAL_UUID.'/../invoices'],
            ['GET', '/api/v1/seams/sibling/deals/'.self::DEAL_UUID.'/invoices#frag'],
            ['GET', '/api/v1/seams/sibling/deals/'.self::DEAL_UUID.'/invoices%2f..'],
        ];
        foreach ($blockedTargets as [$badMethod, $badTarget]) {
            try {
                $_ = $adapter->executeDelegatedRead($handle, $ctx, $badMethod, $badTarget);
                self::fail(sprintf('Expected %s %s to be rejected with 403.', $badMethod, $badTarget));
            } catch (DomainProblem $e) {
                self::assertSame(403, $e->httpStatus(), $badMethod.' '.$badTarget);
            }
        }
        self::assertCount($beforeCount, $state->capturedRequests, 'Blocked routes must never invoke upstream transport.');
    }

    #[Test]
    public function rejectsKeyRotationOldKeyBadTypesTtl46AudReplayUnavailableIssuerAndS04(): void
    {
        $now = new DateTimeImmutable('2026-12-16T10:00:00Z', new DateTimeZone('UTC'));
        $n = $now->getTimestamp();
        $installed = $this->makeInstalledAiFina($now);
        $ssoIssuer = Ed25519SiblingTokenIssuer::generateForTesting('ed25519:launch-k1');
        $k1Seed = str_repeat(chr(31), 32);
        $k2Seed = str_repeat(chr(32), 32);
        $k1Pub = sodium_crypto_sign_publickey(sodium_crypto_sign_seed_keypair($k1Seed));
        $k2Pub = sodium_crypto_sign_publickey(sodium_crypto_sign_seed_keypair($k2Seed));
        $codec = new ParitoneSiblingConfirmationV1();

        $epochs = [];
        $jtiStore = [];
        /** @var array<string, array{expires_at_ms: int, method: string, target: string}> $sharedReplay */
        $sharedReplay = [];
        $live = $this->defaultLiveState($installed->id);
        $txLevel = 0;
        $transportCalls = 0;
        $lastLaunchToken = '';
        $lastOboToken = '';
        $activeKeys = ['k1' => $k1Pub];
        $flags = new class {
            public bool $replayOnline = true;
            public bool $keysOnline = true;
        };
        $issuerFn = static fn (array $req): string => $codec->sign($k1Seed, 'k1', $req);

        $sso = $this->makeSsoService($installed, $ssoIssuer, static function () use (&$now): DateTimeImmutable {
            return $now;
        }, $epochs, $jtiStore);
        $issueAction = $this->makeIssueAction($sso, $live, static function () use (&$now): DateTimeImmutable {
            return $now;
        });

        $adapter = new SiblingServerLaunchAdapter(
            launchAction: $issueAction,
            ssoService: $sso,
            liveStateResolver: static function () use (&$live): array {
                /** @var array{active_company_id: string, active_role_id: string, installed_app_id: string, app_seat_allocation_id: string, seat_expires_at: string, assignment_version: int, app_grant_epoch: int, rev_epoch: int, policy_epoch: int, role_epoch: int, app_seat_epoch: int, aifina_policy_epoch: ?int, mapping_version: int} $live */
                return $live;
            },
            confirmationCodec: $codec,
            f1GatewayGuard: new SiblingF1ReadOnlyGatewayGuard([self::ORIGIN], enabled: false),
            redeemInvoker: static function (string $tok, string $aud, string $nonce, string $acc) use ($sso, &$lastLaunchToken, &$lastOboToken): array {
                $lastLaunchToken = $tok;
                $res = $sso->redeemLaunchToken($tok, $aud, $nonce, $acc);
                $lastOboToken = $res['access_token'];

                return $res;
            },
            clock: static function () use (&$now): DateTimeImmutable {
                return $now;
            },
            db: $this->makeTxLevelStub($txLevel),
            confirmationIssuer: static function (array $req) use (&$issuerFn): string {
                return $issuerFn($req);
            },
            verifyingKeysProvider: static function () use (&$activeKeys, $flags): array {
                if (! $flags->keysOnline) {
                    throw new RuntimeException('key ring unavailable');
                }

                return $activeKeys;
            },
            replayJournalChecker: static function (string $jti, int $nowMs, string $method, string $target) use (&$sharedReplay, $flags): void {
                if (! $flags->replayOnline) {
                    throw new RuntimeException('replay journal offline');
                }
                ParitoneSiblingConfirmationV1::consumeJtiSingleUse($sharedReplay, $jti, $nowMs, $method, $target);
            },
            httpTransport: static function () use (&$transportCalls): array {
                ++$transportCalls;

                return ['status' => 200, 'body' => '{"ok":true}'];
            },
            f1DelegatedReadEnabled: true,
        );

        $ctx = $this->makeContext('rest', null, policyEpoch: 4);
        $target = '/api/v1/seams/sibling/deals/'.self::DEAL_UUID.'/invoices';

        // 1. Key rotation k1 -> k2: old key k1 rejected (401, context closed); fresh context with k2 succeeds.
        $activeKeys = ['k2' => $k2Pub];
        $h1 = $adapter->openServerContext($ctx, 'aifina_deal_postings_tab')['context_handle'];
        $this->expectDomainStatus(fn (): array => $adapter->executeDelegatedRead($h1, $ctx, 'GET', $target), 401);
        self::assertSame(0, $adapter->activeContextCount());
        self::assertSame(0, $transportCalls);

        $issuerFn = static fn (array $req): string => $codec->sign($k2Seed, 'k2', $req);
        $h2 = $adapter->openServerContext($ctx, 'aifina_deal_postings_tab')['context_handle'];
        $okAfterRotate = $adapter->executeDelegatedRead($h2, $ctx, 'GET', $target);
        self::assertSame('k2', $okAfterRotate['kid']);
        self::assertSame(1, $transportCalls);

        // 2. Duplicate JTI (both issuer repeat & cross-replica shared replay store) -> 401, closes context.
        $reusedJti = $okAfterRotate['jti'];
        $issuerFn = static fn (array $req): string => $codec->sign($k2Seed, 'k2', [...$req, 'jti' => $reusedJti]);
        $this->expectDomainStatus(fn (): array => $adapter->executeDelegatedRead($h2, $ctx, 'GET', $target), 401);
        self::assertSame(0, $adapter->activeContextCount());

        // 3. Cross-replica JTI already seen in shared replay store on Replica B -> 401.
        $replicaJti = '01960000-0000-7000-8000-999999990001';
        ParitoneSiblingConfirmationV1::consumeJtiSingleUse($sharedReplay, $replicaJti, $n * 1000, 'GET', $target);
        $hReplica = $adapter->openServerContext($ctx, 'aifina_deal_postings_tab')['context_handle'];
        $issuerFn = static fn (array $req): string => $codec->sign($k2Seed, 'k2', [...$req, 'jti' => $replicaJti]);
        $this->expectDomainStatus(fn (): array => $adapter->executeDelegatedRead($hReplica, $ctx, 'GET', $target), 401);
        self::assertSame(0, $adapter->activeContextCount());

        // 4. Matrix of invalid issuer outputs / types / TTL / audience / bindings / unavailable dependencies.
        $invalidCases = [
            'unsupported_typ' => [
                static function (array $req) use ($k2Seed): string {
                    return self::signCustomHeader($k2Seed, 'k2', 'JWT', $req);
                },
                401,
            ],
            'direct_crm_launch_token' => [
                static function () use (&$lastLaunchToken): string {
                    return $lastLaunchToken;
                },
                403,
            ],
            'direct_obo_access_token' => [
                static function () use (&$lastOboToken): string {
                    return $lastOboToken;
                },
                403,
            ],
            'ttl_46s' => [
                static fn (array $req): string => $codec->sign($k2Seed, 'k2', [...$req, 'exp' => $req['iat'] + 46]),
                401,
            ],
            'future_iat_n_plus_6' => [
                static fn (array $req): string => $codec->sign($k2Seed, 'k2', [...$req, 'iat' => $req['iat'] + 6, 'exp' => $req['iat'] + 45]),
                401,
            ],
            'wrong_aud' => [
                static fn (array $req): string => $codec->sign($k2Seed, 'k2', [...$req, 'aud' => 'https://aifina.internal.flex1.ru']),
                401,
            ],
            'epoch_min_only' => [
                static function (array $req) use ($codec, $k2Seed): string {
                    unset($req['aifina_policy_epoch']);
                    $req['aifina_epoch_min'] = 7;

                    return $codec->sign($k2Seed, 'k2', $req);
                },
                401,
            ],
            'missing_request_binding' => [
                static function (array $req) use ($codec, $k2Seed): string {
                    unset($req['request_binding']);

                    return $codec->sign($k2Seed, 'k2', $req);
                },
                403,
            ],
            'extra_binding_field' => [
                static function (array $req) use ($codec, $k2Seed): string {
                    /** @var array<string, mixed> $b */
                    $b = $req['request_binding'];
                    $b['extra'] = 'nope';
                    $req['request_binding'] = $b;

                    return $codec->sign($k2Seed, 'k2', $req);
                },
                403,
            ],
            'wrong_binding_target' => [
                static function (array $req) use ($codec, $k2Seed): string {
                    /** @var array<string, mixed> $b */
                    $b = $req['request_binding'];
                    $b['target'] = '/api/v1/seams/sibling/screens/invoice';
                    $req['request_binding'] = $b;

                    return $codec->sign($k2Seed, 'k2', $req);
                },
                403,
            ],
            'wrong_binding_body_sha256' => [
                static function (array $req) use ($codec, $k2Seed): string {
                    /** @var array<string, mixed> $b */
                    $b = $req['request_binding'];
                    $b['body_sha256'] = str_repeat('a', 64);
                    $req['request_binding'] = $b;

                    return $codec->sign($k2Seed, 'k2', $req);
                },
                403,
            ],
            'wrong_binding_mapping_version' => [
                static function (array $req) use ($codec, $k2Seed): string {
                    /** @var array<string, mixed> $b */
                    $b = $req['request_binding'];
                    $b['mapping_version'] = 99;
                    $req['request_binding'] = $b;

                    return $codec->sign($k2Seed, 'k2', $req);
                },
                403,
            ],
            'wrong_aifina_epoch_in_token' => [
                static fn (array $req): string => $codec->sign($k2Seed, 'k2', [...$req, 'aifina_policy_epoch' => 8]),
                409,
            ],
            'wrong_crm_epoch_in_token' => [
                static fn (array $req): string => $codec->sign($k2Seed, 'k2', [...$req, 'sibling_policy_epoch' => 5]),
                409,
            ],
            'issuer_unavailable_throw' => [
                static function (): string {
                    throw new RuntimeException('issuer offline');
                },
                503,
            ],
            'issuer_empty_token' => [
                static fn (): string => '',
                503,
            ],
        ];

        foreach ($invalidCases as $label => [$badIssuer, $expectedStatus]) {
            $issuerFn = $badIssuer;
            $h = $adapter->openServerContext($ctx, 'aifina_deal_postings_tab')['context_handle'];
            $this->expectDomainStatus(fn (): array => $adapter->executeDelegatedRead($h, $ctx, 'GET', $target), $expectedStatus, $label);
            self::assertSame(0, $adapter->activeContextCount(), 'Context must close after '.$label);
        }

        // 5. Confirmation already at exp (no +5s skew expansion on dispatch) -> 401.
        $issuerFn = static fn (array $req): string => $codec->sign($k2Seed, 'k2', [...$req, 'iat' => $n - 45, 'exp' => $n]);
        $hExp = $adapter->openServerContext($ctx, 'aifina_deal_postings_tab')['context_handle'];
        $this->expectDomainStatus(fn (): array => $adapter->executeDelegatedRead($hExp, $ctx, 'GET', $target), 401, 'exp_equals_now');
        self::assertSame(0, $adapter->activeContextCount());

        // 6. Unavailable verifying key ring -> 503.
        $issuerFn = static fn (array $req): string => $codec->sign($k2Seed, 'k2', $req);
        $hKeys = $adapter->openServerContext($ctx, 'aifina_deal_postings_tab')['context_handle'];
        $flags->keysOnline = false;
        $this->expectDomainStatus(fn (): array => $adapter->executeDelegatedRead($hKeys, $ctx, 'GET', $target), 503, 'keys_offline');
        $flags->keysOnline = true;
        self::assertSame(0, $adapter->activeContextCount());

        // 7. Unavailable replay journal -> 503.
        $hReplay = $adapter->openServerContext($ctx, 'aifina_deal_postings_tab')['context_handle'];
        $flags->replayOnline = false;
        $this->expectDomainStatus(fn (): array => $adapter->executeDelegatedRead($hReplay, $ctx, 'GET', $target), 503, 'replay_offline');
        $flags->replayOnline = true;
        self::assertSame(0, $adapter->activeContextCount());

        // 8. S04: external I/O inside an open DB transaction forbidden -> 500 before transport.
        $hTx = $adapter->openServerContext($ctx, 'aifina_deal_postings_tab')['context_handle'];
        $txLevel = 1;
        $this->expectDomainStatus(fn (): array => $adapter->executeDelegatedRead($hTx, $ctx, 'GET', $target), 500, 's04_inside_tx');
        $txLevel = 0;

        self::assertSame(1, $transportCalls, 'Only the single valid k2 read should reach upstream transport.');
    }

    #[Test]
    public function z259IndependentEpochChangesUnknownP7MidFlightDriftAndRollbackOpenOnlyCompanyO(): void
    {
        $now = new DateTimeImmutable('2026-12-16T10:00:00Z', new DateTimeZone('UTC'));
        $installed = $this->makeInstalledAiFina($now);
        $ssoIssuer = Ed25519SiblingTokenIssuer::generateForTesting('ed25519:launch-k1');
        $k1Seed = str_repeat(chr(41), 32);
        $k2Seed = str_repeat(chr(42), 32);
        $k1Pub = sodium_crypto_sign_publickey(sodium_crypto_sign_seed_keypair($k1Seed));
        $k2Pub = sodium_crypto_sign_publickey(sodium_crypto_sign_seed_keypair($k2Seed));
        $codec = new ParitoneSiblingConfirmationV1();

        $epochs = [];
        $jtiStore = [];
        /** @var array<string, array{expires_at_ms: int, method: string, target: string}> $sharedReplay */
        $sharedReplay = [];
        $live = $this->defaultLiveState($installed->id);
        $resState = new class {
            public bool $resolverOnline = true;
        };
        $activeKeys = ['k1' => $k1Pub];
        $signingSeed = $k1Seed;
        $signingKid = 'k1';
        /** @var ?Closure(): void $onIssue */
        $onIssue = null;
        $transportCalls = 0;
        $upstreamStatus = 200;

        $sso = $this->makeSsoService($installed, $ssoIssuer, static function () use (&$now): DateTimeImmutable {
            return $now;
        }, $epochs, $jtiStore);
        $issueAction = $this->makeIssueAction($sso, $live, static function () use (&$now): DateTimeImmutable {
            return $now;
        });

        $adapter = new SiblingServerLaunchAdapter(
            launchAction: $issueAction,
            ssoService: $sso,
            liveStateResolver: static function () use (&$live, $resState): array {
                if (! $resState->resolverOnline) {
                    throw new RuntimeException('resolver offline');
                }

                /** @var array{active_company_id: string, active_role_id: string, installed_app_id: string, app_seat_allocation_id: string, seat_expires_at: string, assignment_version: int, app_grant_epoch: int, rev_epoch: int, policy_epoch: int, role_epoch: int, app_seat_epoch: int, aifina_policy_epoch: ?int, mapping_version: int} $live */
                return $live;
            },
            confirmationCodec: $codec,
            f1GatewayGuard: new SiblingF1ReadOnlyGatewayGuard([self::ORIGIN], enabled: false),
            clock: static function () use (&$now): DateTimeImmutable {
                return $now;
            },
            confirmationIssuer: static function (array $req) use ($codec, &$signingSeed, &$signingKid, &$onIssue): string {
                $tok = $codec->sign($signingSeed, $signingKid, $req);
                if ($onIssue !== null) {
                    $onIssue();
                }

                return $tok;
            },
            verifyingKeysProvider: static function () use (&$activeKeys): array {
                return $activeKeys;
            },
            replayJournalChecker: static function (string $jti, int $nowMs, string $method, string $target) use (&$sharedReplay): void {
                ParitoneSiblingConfirmationV1::consumeJtiSingleUse($sharedReplay, $jti, $nowMs, $method, $target);
            },
            httpTransport: static function () use (&$transportCalls, &$upstreamStatus): array {
                ++$transportCalls;

                return ['status' => $upstreamStatus, 'body' => '{"ok":true}'];
            },
            f1DelegatedReadEnabled: true,
        );

        $ctxC4 = $this->makeContext('rest', null, policyEpoch: 4, companyId: self::COMPANY_O);
        $target = '/api/v1/seams/sibling/deals/'.self::DEAL_UUID.'/invoices';

        // 1. Unknown / zero p7 and unknown / zero mapping_version fail closed with 503.
        foreach ([null, 0] as $badP7) {
            $live = $this->defaultLiveState($installed->id);
            $h = $adapter->openServerContext($ctxC4, 'aifina_deal_postings_tab')['context_handle'];
            $live['aifina_policy_epoch'] = $badP7;
            $this->expectDomainStatus(fn (): array => $adapter->executeDelegatedRead($h, $ctxC4, 'GET', $target), 503, 'bad_p7');
            self::assertSame(0, $adapter->activeContextCount());
        }

        $live = $this->defaultLiveState($installed->id);
        $hMap = $adapter->openServerContext($ctxC4, 'aifina_deal_postings_tab')['context_handle'];
        $live['mapping_version'] = 0;
        $this->expectDomainStatus(fn (): array => $adapter->executeDelegatedRead($hMap, $ctxC4, 'GET', $target), 503, 'zero_mapping_version');
        self::assertSame(0, $adapter->activeContextCount());

        // 2. Shift ONLY Aifina p7 -> p8 (CRM stays c4) -> old confirmation/context closed (409).
        $live = $this->defaultLiveState($installed->id);
        $hP = $adapter->openServerContext($ctxC4, 'aifina_deal_postings_tab')['context_handle'];
        $live['aifina_policy_epoch'] = 8;
        $this->expectDomainStatus(fn (): array => $adapter->executeDelegatedRead($hP, $ctxC4, 'GET', $target), 409, 'p7_to_p8_only');
        self::assertSame(0, $adapter->activeContextCount());

        // 3. Clean copy: shift ONLY CRM c4 -> c5 (Aifina stays p7) -> old confirmation/context closed (409).
        $live = $this->defaultLiveState($installed->id);
        $hC = $adapter->openServerContext($ctxC4, 'aifina_deal_postings_tab')['context_handle'];
        $live['policy_epoch'] = 5;
        $this->expectDomainStatus(fn (): array => $adapter->executeDelegatedRead($hC, $ctxC4, 'GET', $target), 409, 'c4_to_c5_only');
        self::assertSame(0, $adapter->activeContextCount());

        // 4. Mid-flight TOCTOU drift during confirmation issuance -> closed before dispatch (409).
        $live = $this->defaultLiveState($installed->id);
        $hToctou = $adapter->openServerContext($ctxC4, 'aifina_deal_postings_tab')['context_handle'];
        $onIssue = static function () use (&$live): void {
            $live['aifina_policy_epoch'] = 8;
        };
        $this->expectDomainStatus(fn (): array => $adapter->executeDelegatedRead($hToctou, $ctxC4, 'GET', $target), 409, 'toctou_p7_drift');
        $onIssue = null;
        self::assertSame(0, $adapter->activeContextCount());
        self::assertSame(0, $transportCalls);

        // 5. Resolver offline -> 503.
        $live = $defaultLiveState = $this->defaultLiveState($installed->id);
        unset($defaultLiveState);
        $hRes = $adapter->openServerContext($ctxC4, 'aifina_deal_postings_tab')['context_handle'];
        $resState->resolverOnline = false;
        $this->expectDomainStatus(fn (): array => $adapter->executeDelegatedRead($hRes, $ctxC4, 'GET', $target), 503, 'resolver_offline');
        $resState->resolverOnline = true;
        self::assertSame(0, $adapter->activeContextCount());

        // 6. Upstream 409 closes disputed delegation.
        $live = $this->defaultLiveState($installed->id);
        $hUp = $adapter->openServerContext($ctxC4, 'aifina_deal_postings_tab')['context_handle'];
        $upstreamStatus = 409;
        $this->expectDomainStatus(fn (): array => $adapter->executeDelegatedRead($hUp, $ctxC4, 'GET', $target), 409, 'upstream_409');
        $upstreamStatus = 200;
        self::assertSame(0, $adapter->activeContextCount());

        // 7. Recovery with k2, c5, p8 opens ONLY company O; foreign company B fails with 409.
        $live = $this->defaultLiveState($installed->id);
        $live['policy_epoch'] = 5;
        $live['aifina_policy_epoch'] = 8;
        $activeKeys = ['k2' => $k2Pub];
        $signingSeed = $k2Seed;
        $signingKid = 'k2';
        $ctxC5O = $this->makeContext('rest', null, policyEpoch: 5, companyId: self::COMPANY_O);
        $ctxC5B = $this->makeContext('rest', null, policyEpoch: 5, companyId: self::COMPANY_B);

        $openedO = $adapter->openServerContext($ctxC5O, 'aifina_deal_postings_tab');
        $readO = $adapter->executeDelegatedRead($openedO['context_handle'], $ctxC5O, 'GET', $target);
        self::assertSame(200, $readO['status']);
        self::assertSame('k2', $readO['kid']);
        self::assertSame(5, $readO['versions']['crm_policy_epoch']);
        self::assertSame(8, $readO['versions']['aifina_policy_epoch']);

        $this->expectDomainStatus(fn (): array => $adapter->executeDelegatedRead($openedO['context_handle'], $ctxC5B, 'GET', $target), 409, 'company_B_blocked');
        self::assertSame(0, $adapter->activeContextCount());

        // 8. Rollback disables F1 read immediately while keeping company link intact.
        $openedO2 = $adapter->openServerContext($ctxC5O, 'aifina_deal_postings_tab');
        $adapter->setF1DelegatedReadEnabled(false);
        self::assertSame(1, $adapter->closeAllForScope(self::ACCOUNT_ID, self::COMPANY_O, $installed->id, 'rollback'));
        self::assertSame(0, $adapter->activeContextCount());
        $this->expectDomainStatus(fn (): array => $adapter->executeDelegatedRead($openedO2['context_handle'], $ctxC5O, 'GET', $target), 503, 'rollback_disabled');
    }

    /**
     * @param Closure(): mixed $fn
     */
    private function expectDomainStatus(Closure $fn, int $expectedStatus, string $label = ''): void
    {
        try {
            $_ = $fn();
            self::fail(sprintf('Expected HTTP %d (%s).', $expectedStatus, $label));
        } catch (DomainProblem $e) {
            self::assertSame($expectedStatus, $e->httpStatus(), sprintf('%s: got %d (%s)', $label, $e->httpStatus(), $e->errorCode));
        }
    }

    /**
     * @param non-empty-string $seed
     * @param array<string, mixed> $claims
     */
    private static function signCustomHeader(string $seed, string $kid, string $typ, array $claims): string
    {
        $kp = sodium_crypto_sign_seed_keypair($seed);
        $sk = sodium_crypto_sign_secretkey($kp);
        $headerJson = json_encode(['alg' => 'EdDSA', 'crv' => 'Ed25519', 'kid' => $kid, 'typ' => $typ], JSON_THROW_ON_ERROR);
        $payloadJson = json_encode($claims, JSON_THROW_ON_ERROR);
        $b64 = static fn (string $s): string => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
        $input = $b64($headerJson).'.'.$b64($payloadJson);
        $sig = sodium_crypto_sign_detached($input, $sk);

        return $input.'.'.$b64($sig);
    }

    /**
     * @return array{
     *   active_company_id: string,
     *   active_role_id: string,
     *   installed_app_id: string,
     *   app_seat_allocation_id: string,
     *   seat_expires_at: string,
     *   assignment_version: int,
     *   app_grant_epoch: int,
     *   rev_epoch: int,
     *   policy_epoch: int,
     *   role_epoch: int,
     *   app_seat_epoch: int,
     *   aifina_policy_epoch: ?int,
     *   mapping_version: int
     * }
     */
    private function defaultLiveState(string $installedAppId): array
    {
        return [
            'active_company_id' => self::COMPANY_O,
            'active_role_id' => self::ROLE_PRIMARY,
            'installed_app_id' => $installedAppId,
            'app_seat_allocation_id' => self::SEAT_ID,
            'seat_expires_at' => '2026-12-16T12:00:00Z',
            'assignment_version' => 7,
            'app_grant_epoch' => 1,
            'rev_epoch' => 5,
            'policy_epoch' => 4,
            'role_epoch' => 12,
            'app_seat_epoch' => 6,
            'aifina_policy_epoch' => 7,
            'mapping_version' => 3,
        ];
    }

    /**
     * @param array<string, mixed> $live
     */
    private function makeIssueAction(
        SiblingSsoDelegationService $sso,
        array &$live,
        Closure $clock,
    ): IssueSiblingLaunchTokenAction {
        return new IssueSiblingLaunchTokenAction(
            ssoService: $sso,
            seatContextResolver: static function () use (&$live): array {
                return [
                    'capabilities' => ['aifina.ledger.read', 'aifina.reconciliation.read'],
                    'seat_allocation_id' => (string) $live['app_seat_allocation_id'],
                    'seat_account_id' => self::ACCOUNT_ID,
                    'seat_holder_user_id' => self::ACTOR_ID,
                    'seat_expires_at' => (string) $live['seat_expires_at'],
                    'rev_epoch' => (int) $live['rev_epoch'],
                    'role_epoch' => (int) $live['role_epoch'],
                    'app_seat_epoch' => (int) $live['app_seat_epoch'],
                    'expected_app_seat_epoch' => (int) $live['app_seat_epoch'],
                    'expected_policy_epoch' => (int) $live['policy_epoch'],
                    'seat_active_company_id' => (string) $live['active_company_id'],
                    'seat_active_role_id' => (string) $live['active_role_id'],
                    'seat_read_only_over_quota' => false,
                    'is_account_owner' => false,
                    'entitled_features' => [SiblingSsoDelegationService::FEATURE_AIFINA_FEDERATION],
                    'pool_occupancy' => [
                        'pool_id' => '01960000-0000-7000-8000-000000005099',
                        'owner_matches' => true,
                        'granted' => '50',
                        'used' => '1',
                        'held' => '0',
                        'active_count' => 1,
                        'available' => '49',
                        'consistent' => true,
                        'active_allocation_ids' => [(string) $live['app_seat_allocation_id']],
                    ],
                ];
            },
            clock: $clock,
        );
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
            id: '01960000-0000-7000-8000-000000000333',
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

    private function makeContext(
        string $channel,
        ?string $callerCell,
        int $policyEpoch,
        string $companyId = self::COMPANY_O,
    ): OperationContext {
        return new OperationContext(
            accountId: SdkUuidV7::fromString(self::ACCOUNT_ID),
            activeCompanyId: SdkUuidV7::fromString($companyId),
            companyMode: 'multi',
            visibleCompanyIds: [self::COMPANY_O, self::COMPANY_B],
            actorUserId: SdkUuidV7::fromString(self::ACTOR_ID),
            activeRoleId: SdkUuidV7::fromString(self::ROLE_PRIMARY),
            orgScopeLtree: 'root.hq',
            licensedAppSlots: ['plan:base', 'app:accounting'],
            policyEpoch: $policyEpoch,
            operationId: SdkUuidV7::fromString(UuidV7::generate()),
            idempotencyKey: 'idem-'.UuidV7::generate(),
            traceparent: self::TRACEPARENT,
            deadlineMonotonicNs: 90_000_000_000,
            channel: $channel,
            callerCell: $callerCell,
        );
    }

    private function makeTxLevelStub(int &$txLevel): ConnectionInterface
    {
        $stub = self::createStub(ConnectionInterface::class);
        $stub->method('transactionLevel')->willReturnCallback(static function () use (&$txLevel): int {
            return $txLevel;
        });

        return $stub;
    }
}
