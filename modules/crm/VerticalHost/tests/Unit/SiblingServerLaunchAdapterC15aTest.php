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
use FlexCrm\Modules\VerticalHost\Application\Actions\IssueSiblingLaunchTokenInput;
use FlexCrm\Modules\VerticalHost\Application\Actions\RedeemSiblingLaunchTokenAction;
use FlexCrm\Modules\VerticalHost\Application\Actions\RedeemSiblingLaunchTokenInput;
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

final class SiblingServerLaunchAdapterC15aTest extends TestCase
{
    private const string ACCOUNT_ID = '01960000-0000-7000-8000-000000000042';
    private const string COMPANY_O = '01960000-0000-7000-8000-000000000201';
    private const string COMPANY_B = '01960000-0000-7000-8000-000000000202';
    private const string ACTOR_ID = '01960000-0000-7000-8000-000000000777';
    private const string ROLE_PRIMARY = '01960000-0000-7000-8000-000000000901';
    private const string ROLE_CHANGED = '01960000-0000-7000-8000-000000000902';
    private const string SEAT_ID = '01960000-0000-7000-8000-000000008812';
    private const string SEAT_CHANGED = '01960000-0000-7000-8000-000000008813';
    private const string DEAL_UUID = '01960000-0000-7000-8000-000000000555';
    private const string ORIGIN = 'https://crm.example.test';
    private const string TRACEPARENT = '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01';

    #[Test]
    public function z258EnforcesSingleUseLaunchServerOnlyObo45sConfirmationReplicaReplayAndLostResponseRecovery(): void
    {
        $now = new DateTimeImmutable('2026-12-16T10:00:00Z', new DateTimeZone('UTC'));
        $n = $now->getTimestamp();
        $installed = $this->makeInstalledAiFina($now);
        $issuer = Ed25519SiblingTokenIssuer::generateForTesting('ed25519:k1');
        $confirmSeed = str_repeat(chr(11), 32);
        $confirmPub = sodium_crypto_sign_publickey(sodium_crypto_sign_seed_keypair($confirmSeed));
        $confirmKeys = ['k1' => $confirmPub];

        $epochs = [];
        $jtiStore = [];
        /** @var array<string, array{expires_at_ms: int, method: string, target: string}> $msg3Replay */
        $msg3Replay = [];
        /** @var list<array<string, scalar|null>> $logs */
        $logs = [];

        $live = $this->defaultLiveState($installed->id);
        $liveResolver = static function () use (&$live): array {
            return $live;
        };
        $sso = $this->makeSsoService($installed, $issuer, static function () use (&$now): DateTimeImmutable {
            return $now;
        }, $epochs, $jtiStore);
        $issueAction = $this->makeIssueAction($sso, $live, static function () use (&$now): DateTimeImmutable {
            return $now;
        });

        $capturedLaunchToken = '';
        $capturedNonce = '';
        $capturedOboToken = '';
        $redeemCalls = 0;
        $adapter = new SiblingServerLaunchAdapter(
            launchAction: $issueAction,
            ssoService: $sso,
            liveStateResolver: $liveResolver,
            confirmationCodec: new ParitoneSiblingConfirmationV1(),
            f1GatewayGuard: new SiblingF1ReadOnlyGatewayGuard([self::ORIGIN], enabled: false),
            redeemInvoker: static function (string $tok, string $aud, string $nonce, string $acc) use ($sso, &$capturedLaunchToken, &$capturedNonce, &$capturedOboToken, &$redeemCalls): array {
                $capturedLaunchToken = $tok;
                $capturedNonce = $nonce;
                ++$redeemCalls;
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
        );

        // 1. Open server-side OBO context from browser-originated ctx; zero tokens leave server or enter logs.
        $browserCtx = $this->makeContext('rest', null, policyEpoch: 4);
        $opened = $adapter->openServerContext($browserCtx, 'aifina_deal_postings_tab', 'sales.deal:'.self::DEAL_UUID);
        self::assertSame('active', $opened['status']);
        self::assertSame(900, $opened['max_ttl_seconds']);
        self::assertSame($n + 900, $opened['expires_at_unix']);
        self::assertSame(4, $opened['versions']['crm_policy_epoch']);
        self::assertSame(7, $opened['versions']['aifina_policy_epoch']);
        self::assertSame(1, $redeemCalls);
        self::assertSame(1, $adapter->activeContextCount());
        self::assertSame([], $jtiStore, 'Single-use launch JTI must be consumed once on redeem.');

        $encodedOpened = json_encode($opened, JSON_THROW_ON_ERROR);
        $encodedLogs = json_encode($logs, JSON_THROW_ON_ERROR);
        foreach ([$capturedLaunchToken, $capturedNonce, $capturedOboToken] as $secret) {
            self::assertNotSame('', $secret);
            self::assertStringNotContainsString($secret, $encodedOpened);
            self::assertStringNotContainsString($secret, $encodedLogs);
        }
        self::assertArrayNotHasKey('launch_token', $opened);
        self::assertArrayNotHasKey('access_token', $opened);
        self::assertArrayNotHasKey('nonce', $opened);
        self::assertArrayNotHasKey('session_id', $logs[0]);

        // 2. Concurrent/duplicate redemption of the same 60s launch token (Replica A vs Replica B) -> strictly 0 second successes.
        $replicaBRedeemAction = new RedeemSiblingLaunchTokenAction($sso);
        $wireCtx = $this->makeContext('wire', 'crm', policyEpoch: 4);
        try {
            $_ = $replicaBRedeemAction->execute(
                new RedeemSiblingLaunchTokenInput($capturedLaunchToken, SiblingSsoDelegationService::DEFAULT_AIFINA_AUDIENCE, $capturedNonce),
                $wireCtx,
            );
            self::fail('Expected duplicate/concurrent launch_token redeem to fail closed with 401.');
        } catch (DomainProblem $e) {
            self::assertSame('auth.sibling_launch_token_replayed', $e->errorCode);
            self::assertSame(401, $e->httpStatus());
        }

        // Direct launch_token submitted as Message 3 confirmation MUST be rejected with 401.
        $codec = new ParitoneSiblingConfirmationV1();
        $issuerPub = base64_decode($issuer->publicKeyBase64(), true);
        self::assertIsString($issuerPub);
        try {
            $_ = $adapter->verifyMessage3Confirmation(
                $capturedLaunchToken,
                ['ed25519:k1' => $issuerPub],
                $n,
                7,
                'GET',
                '/api/v1/seams/sibling/deals/'.self::DEAL_UUID.'/invoices',
                $msg3Replay,
                $n * 1000,
            );
            self::fail('Expected direct CRM launch_token to be rejected as Message 3.');
        } catch (DomainProblem $e) {
            self::assertSame(401, $e->httpStatus());
        }

        // 3. Compare Message 3 confirmation TTLs: 45s accepted once; 46s, wrong aud, future iat=n+6, n+51 rejected; same jti on Replica B rejected.
        $validMsg3 = $codec->sign($confirmSeed, 'k1', $this->msg3Claims('jti-z258-ok', $n, 45, 4, 7));
        $verified = $adapter->verifyMessage3Confirmation(
            $validMsg3,
            $confirmKeys,
            $n,
            7,
            'GET',
            '/api/v1/seams/sibling/deals/'.self::DEAL_UUID.'/invoices',
            $msg3Replay,
            $n * 1000,
        );
        self::assertSame(4, $verified['sibling_policy_epoch']);
        self::assertSame(7, $verified['exact_policy_epoch']);

        // Replay the exact same jti on Replica B (different adapter instance, shared replay store) -> 401!
        $replicaB = new SiblingServerLaunchAdapter(
            launchAction: $issueAction,
            ssoService: $sso,
            liveStateResolver: $liveResolver,
            confirmationCodec: $codec,
            f1GatewayGuard: new SiblingF1ReadOnlyGatewayGuard([self::ORIGIN], enabled: false),
            clock: static fn (): DateTimeImmutable => $now,
        );
        try {
            $_ = $replicaB->verifyMessage3Confirmation(
                $validMsg3,
                $confirmKeys,
                $n + 1,
                7,
                'POST',
                '/api/v1/seams/sibling/invoice/grid-window',
                $msg3Replay,
                ($n + 1) * 1000,
            );
            self::fail('Expected same jti replay on Replica B to fail closed with 401.');
        } catch (DomainProblem $e) {
            self::assertSame(401, $e->httpStatus());
            self::assertSame('axioma.auth.sibling_token_replayed', $e->context['wire_code'] ?? null);
        }

        // TTL 46s, wrong audience, future iat=n+6, expired n+51 for exp=n+45 -> all 401.
        $badMsg3Cases = [
            'ttl_46s' => [$codec->sign($confirmSeed, 'k1', $this->msg3Claims('jti-46', $n, 46, 4, 7)), $n],
            'wrong_aud' => [$codec->sign($confirmSeed, 'k1', [...$this->msg3Claims('jti-aud', $n, 45, 4, 7), 'aud' => 'https://aifina.internal.flex1.ru']), $n],
            'future_iat_n_plus_6' => [$codec->sign($confirmSeed, 'k1', $this->msg3Claims('jti-fut', $n + 6, 45, 4, 7)), $n],
            'expired_at_n_plus_51' => [$codec->sign($confirmSeed, 'k1', $this->msg3Claims('jti-exp', $n, 45, 4, 7)), $n + 51],
        ];
        foreach ($badMsg3Cases as $label => [$badTok, $evalNow]) {
            try {
                $_ = $adapter->verifyMessage3Confirmation(
                    $badTok,
                    $confirmKeys,
                    $evalNow,
                    7,
                    'GET',
                    '/api/v1/seams/sibling/screens/invoice',
                    $msg3Replay,
                    $evalNow * 1000,
                );
                self::fail(sprintf('Expected Message 3 case "%s" to be rejected.', $label));
            } catch (DomainProblem $e) {
                self::assertSame(401, $e->httpStatus(), $label);
            }
        }

        // 4. Default-disabled F1 browser gateway rejects with 503; zero accounting write routes exist.
        try {
            $_ = $adapter->validateBrowserF1Request(
                'POST',
                '/api/v1/seams/sibling/deals/'.self::DEAL_UUID.'/invoices',
                ['Origin' => self::ORIGIN, 'Sec-Fetch-Site' => 'same-origin', 'X-CSRF-Token' => 'c'],
                'sess-1',
                'c',
            );
            self::fail('Expected default-disabled F1 gateway to fail closed with 503.');
        } catch (DomainProblem $e) {
            self::assertSame(503, $e->httpStatus());
            self::assertSame('sibling.f1_profile_disabled', $e->errorCode);
        }

        // 5. Lost response AFTER atomic redeem commits -> stale context closed, uncertain exchange reconciled, fresh exchange succeeds once.
        $dropNext = true;
        $lostAdapter = new SiblingServerLaunchAdapter(
            launchAction: $issueAction,
            ssoService: $sso,
            liveStateResolver: $liveResolver,
            confirmationCodec: $codec,
            f1GatewayGuard: new SiblingF1ReadOnlyGatewayGuard([self::ORIGIN], enabled: false),
            redeemInvoker: static function (string $tok, string $aud, string $nonce, string $acc) use ($sso, &$dropNext): array {
                // Consume atomically first (simulates server committing before network drop).
                $_ = $sso->redeemLaunchToken($tok, $aud, $nonce, $acc);
                if ($dropNext) {
                    $dropNext = false;
                    throw new RuntimeException('tcp_reset_after_redeem_commit');
                }
                self::fail('Unexpected branch');
            },
            auditLogger: static function (array $entry) use (&$logs): void {
                $logs[] = $entry;
            },
            clock: static fn (): DateTimeImmutable => $now,
        );
        $lostExchangeId = '';
        try {
            $_ = $lostAdapter->openServerContext($browserCtx, 'aifina_deal_postings_tab');
            self::fail('Expected lost redeem response to fail closed.');
        } catch (DomainProblem $e) {
            self::assertSame(503, $e->httpStatus());
            self::assertSame('auth.sibling_redeem_uncertain', $e->errorCode);
            $rawExchangeId = $e->context['exchange_id'] ?? '';
            $lostExchangeId = is_string($rawExchangeId) ? $rawExchangeId : '';
            self::assertNotSame('', $lostExchangeId);
            self::assertArrayNotHasKey('launch_token', $e->context);
            self::assertArrayNotHasKey('access_token', $e->context);
        }
        $reconciled = $lostAdapter->reconcileExchange($lostExchangeId);
        self::assertSame('uncertain_closed', $reconciled['status']);
        self::assertSame('start_new_exchange', $reconciled['recovery_action']);
        self::assertSame(0, $lostAdapter->activeContextCount());

        // Fresh exchange after reconciliation succeeds cleanly (via normal adapter).
        $fresh = $adapter->openServerContext($browserCtx, 'aifina_deal_postings_tab');
        self::assertSame('active', $fresh['status']);
        self::assertNotSame($opened['context_handle'], $fresh['context_handle']);

        // 6. Parallel redeem simulation on two workers sharing the exact same atomic JTI store: strictly 1 wins, 1 gets 401.
        $issuedDirect = $sso->issueLaunchToken(
            ctx: $wireCtx,
            appSlug: 'aifina',
            placementCode: 'aifina_deal_postings_tab',
            activeCapabilities: ['aifina.ledger.read'],
            seatAllocationId: self::SEAT_ID,
        );
        $successes = 0;
        $replays = 0;
        foreach ([$sso, $sso] as $workerSso) {
            try {
                $_ = $workerSso->redeemLaunchToken(
                    $issuedDirect['launch_token'],
                    $issuedDirect['aud'],
                    $issuedDirect['nonce'],
                    self::ACCOUNT_ID,
                );
                ++$successes;
            } catch (DomainProblem $e) {
                self::assertSame(401, $e->httpStatus());
                self::assertSame('auth.sibling_launch_token_replayed', $e->errorCode);
                ++$replays;
            }
        }
        self::assertSame(1, $successes);
        self::assertSame(1, $replays);

        // 7. S04 guard: open DB transaction forbids back-channel redeem.
        $txLevel = 1;
        $dbGuard = $this->makeTxLevelStub($txLevel);
        $txAdapter = new SiblingServerLaunchAdapter(
            launchAction: $issueAction,
            ssoService: $sso,
            liveStateResolver: $liveResolver,
            confirmationCodec: $codec,
            f1GatewayGuard: new SiblingF1ReadOnlyGatewayGuard([self::ORIGIN], enabled: false),
            clock: static fn (): DateTimeImmutable => $now,
            db: $dbGuard,
        );
        try {
            $_ = $txAdapter->openServerContext($browserCtx, 'aifina_deal_postings_tab');
            self::fail('Expected S04 violation when redeeming inside an open DB transaction.');
        } catch (DomainProblem $e) {
            self::assertSame('vertical_host.external_io_inside_tx_forbidden', $e->errorCode);
            self::assertSame(500, $e->httpStatus());
        }
    }

    #[Test]
    public function z259TerminatesDelegationBefore900sOnEpochRoleSeatAssignmentResolverReplayAndKeyChanges(): void
    {
        $now = new DateTimeImmutable('2026-12-16T10:00:00Z', new DateTimeZone('UTC'));
        $n = $now->getTimestamp();
        $installed = $this->makeInstalledAiFina($now);
        $issuer = Ed25519SiblingTokenIssuer::generateForTesting('ed25519:k1');
        $codec = new ParitoneSiblingConfirmationV1();

        $oldSeed = str_repeat(chr(7), 32);
        $newSeed = str_repeat(chr(8), 32);
        $oldPub = sodium_crypto_sign_publickey(sodium_crypto_sign_seed_keypair($oldSeed));
        $newPub = sodium_crypto_sign_publickey(sodium_crypto_sign_seed_keypair($newSeed));

        // Every independent mutation MUST terminate an already-open OBO context EVEN at n+10s (well before 900s).
        $mutationCases = [
            'aifina_p7_to_p8' => [static function (array &$l): void { $l['aifina_policy_epoch'] = 8; }, 409, 'auth.policy_epoch_stale'],
            'crm_c4_to_c5' => [static function (array &$l): void { $l['policy_epoch'] = 5; }, 409, 'auth.policy_epoch_stale'],
            'unknown_aifina_epoch' => [static function (array &$l): void { $l['aifina_policy_epoch'] = null; }, 503, 'auth.sibling_aifina_epoch_unknown'],
            'role_changed' => [static function (array &$l): void { $l['active_role_id'] = self::ROLE_CHANGED; }, 403, 'auth.sibling_delegation_revoked'],
            'role_epoch_changed' => [static function (array &$l): void { $l['role_epoch'] = 13; }, 409, 'auth.policy_epoch_stale'],
            'seat_allocation_changed' => [static function (array &$l): void { $l['app_seat_allocation_id'] = self::SEAT_CHANGED; }, 403, 'auth.sibling_delegation_revoked'],
            'seat_expired' => [static function (array &$l): void { $l['seat_expires_at'] = '2026-12-16T09:59:59Z'; }, 403, 'auth.sibling_delegation_revoked'],
            'seat_epoch_s6_to_s7' => [static function (array &$l): void { $l['app_seat_epoch'] = 7; }, 409, 'auth.policy_epoch_stale'],
            'assignment_7_to_8' => [static function (array &$l): void { $l['assignment_version'] = 8; }, 409, 'auth.policy_epoch_stale'],
            'grant_epoch_bumped' => [static function (array &$l): void { $l['app_grant_epoch'] = 2; }, 409, 'auth.policy_epoch_stale'],
            'rev_epoch_bumped' => [static function (array &$l): void { $l['rev_epoch'] = 6; }, 409, 'auth.policy_epoch_stale'],
        ];

        foreach ($mutationCases as $caseName => [$mutator, $expectedStatus, $expectedCode]) {
            $epochs = [];
            $jtiStore = [];
            $live = $this->defaultLiveState($installed->id);
            $caseResolver = static function () use (&$live): array {
                return $live;
            };
            $caseNow = $now;
            $sso = $this->makeSsoService($installed, $issuer, static function () use (&$caseNow): DateTimeImmutable {
                return $caseNow;
            }, $epochs, $jtiStore);
            $issueAction = $this->makeIssueAction($sso, $live, static function () use (&$caseNow): DateTimeImmutable {
                return $caseNow;
            });
            $adapter = new SiblingServerLaunchAdapter(
                launchAction: $issueAction,
                ssoService: $sso,
                liveStateResolver: $caseResolver,
                confirmationCodec: $codec,
                f1GatewayGuard: new SiblingF1ReadOnlyGatewayGuard([self::ORIGIN], enabled: false),
                clock: static function () use (&$caseNow): DateTimeImmutable {
                    return $caseNow;
                },
            );

            $ctx = $this->makeContext('rest', null, policyEpoch: 4);
            $opened = $adapter->openServerContext($ctx, 'aifina_deal_postings_tab');
            $handle = $opened['context_handle'];

            // Advance 10s (still 890s left before 900s!) and mutate ONLY the tested attribute.
            $caseNow = $now->modify('+10 seconds');
            $mutator($live);

            try {
                $_ = $adapter->assertActiveServerContext($handle, $ctx);
                self::fail(sprintf('Z259 case "%s" unexpectedly remained active.', $caseName));
            } catch (DomainProblem $e) {
                self::assertSame($expectedStatus, $e->httpStatus(), $caseName);
                self::assertSame($expectedCode, $e->errorCode, $caseName);
            }

            // OBO token MUST have been purged permanently even if live state reverts back!
            self::assertSame(0, $adapter->activeContextCount(), $caseName);
            $live = $this->defaultLiveState($installed->id);
            try {
                $_ = $adapter->assertActiveServerContext($handle, $ctx);
                self::fail(sprintf('Z259 case "%s" must stay closed after state reverts.', $caseName));
            } catch (DomainProblem $e) {
                self::assertSame('auth.sibling_context_closed', $e->errorCode, $caseName);
                self::assertSame(401, $e->httpStatus(), $caseName);
            }
        }

        // Disabled resolver closes active context immediately (503).
        $epochs = [];
        $jtiStore = [];
        $live = $this->defaultLiveState($installed->id);
        $resolverState = new class($live) {
            public bool $online = true;
            /**
             * @param array{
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
             *   aifina_policy_epoch: ?int
             * } $live
             */
            public function __construct(public array &$live) {}
        };
        $sso = $this->makeSsoService($installed, $issuer, static fn (): DateTimeImmutable => $now, $epochs, $jtiStore);
        $issueAction = $this->makeIssueAction($sso, $live, static fn (): DateTimeImmutable => $now);
        $adapter = new SiblingServerLaunchAdapter(
            launchAction: $issueAction,
            ssoService: $sso,
            liveStateResolver: static function () use ($resolverState): array {
                if (! $resolverState->online) {
                    throw new RuntimeException('resolver_offline');
                }

                return $resolverState->live;
            },
            confirmationCodec: $codec,
            f1GatewayGuard: new SiblingF1ReadOnlyGatewayGuard([self::ORIGIN], enabled: false),
            clock: static fn (): DateTimeImmutable => $now,
        );
        $ctx = $this->makeContext('rest', null, policyEpoch: 4);
        $opened = $adapter->openServerContext($ctx, 'aifina_deal_postings_tab');
        $resolverState->online = false;
        try {
            $_ = $adapter->assertActiveServerContext($opened['context_handle'], $ctx);
            self::fail('Expected offline resolver to close delegation.');
        } catch (DomainProblem $e) {
            self::assertSame(503, $e->httpStatus());
            self::assertSame('auth.sibling_resolver_unavailable', $e->errorCode);
        }
        self::assertSame(0, $adapter->activeContextCount());

        // Key rotation k1 -> k2 closes old confirmation; recovery + fresh grant with k2 opens ONLY company O (B rejected).
        $msg3Replay = [];
        $oldConfirm = $codec->sign($oldSeed, 'k1', $this->msg3Claims('jti-k1', $n, 45, 4, 7));
        try {
            $_ = $adapter->verifyMessage3Confirmation(
                $oldConfirm,
                ['k2' => $newPub],
                $n,
                8,
                'GET',
                '/api/v1/seams/sibling/deals/'.self::DEAL_UUID.'/invoices',
                $msg3Replay,
                $n * 1000,
            );
            self::fail('Expected rotated key k2 to reject confirmation signed with k1.');
        } catch (DomainProblem $e) {
            self::assertSame(401, $e->httpStatus());
        }

        // Restore resolver with updated CRM c5 / Aifina p8 and active key k2 -> open ONLY company O.
        $resolverState->online = true;
        $live['policy_epoch'] = 5;
        $live['aifina_policy_epoch'] = 8;
        $recoveredCtxO = $this->makeContext('rest', null, policyEpoch: 5, companyId: self::COMPANY_O);
        $recovered = $adapter->openServerContext($recoveredCtxO, 'aifina_deal_postings_tab');
        self::assertSame(self::COMPANY_O, $recovered['scope']['company_id']);
        self::assertSame(5, $recovered['versions']['crm_policy_epoch']);
        self::assertSame(8, $recovered['versions']['aifina_policy_epoch']);

        // Foreign company B cannot reuse company O's context handle.
        $ctxB = $this->makeContext('rest', null, policyEpoch: 5, companyId: self::COMPANY_B);
        try {
            $_ = $adapter->assertActiveServerContext($recovered['context_handle'], $ctxB);
            self::fail('Expected company B to be rejected on company O context handle.');
        } catch (DomainProblem $e) {
            self::assertSame(409, $e->httpStatus());
            self::assertSame('auth.sibling_context_scope_changed', $e->errorCode);
        }

        // Fresh k2 confirmation succeeds at p8.
        $newConfirm = $codec->sign($newSeed, 'k2', $this->msg3Claims('jti-k2', $n, 45, 5, 8));
        $verifiedNew = $adapter->verifyMessage3Confirmation(
            $newConfirm,
            ['k2' => $newPub],
            $n,
            8,
            'GET',
            '/api/v1/seams/sibling/deals/'.self::DEAL_UUID.'/invoices',
            $msg3Replay,
            $n * 1000,
        );
        self::assertSame('k2', $verifiedNew['header']['kid']);
        self::assertSame(8, $verifiedNew['exact_policy_epoch']);
        self::assertSame(5, $verifiedNew['sibling_policy_epoch']);

        // Rollback helper: closeAllForScope clears all remaining active contexts cleanly.
        $recovered2 = $adapter->openServerContext($recoveredCtxO, 'aifina_deal_postings_tab');
        self::assertSame(1, $adapter->activeContextCount());
        self::assertSame(1, $adapter->closeAllForScope(self::ACCOUNT_ID, self::COMPANY_O, $installed->id, 'rollback'));
        self::assertSame(0, $adapter->activeContextCount());
        self::assertSame('revoked', $adapter->reconcileExchange($recovered2['exchange_id'])['status']);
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
     *   aifina_policy_epoch: ?int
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
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function msg3Claims(string $jti, int $iat, int $ttl, int $crmEpoch, int $aifinaEpoch): array
    {
        return [
            'iss' => 'urn:axioma:sibling',
            'aud' => 'urn:axioma:aifina',
            'jti' => $jti,
            'iat' => $iat,
            'exp' => $iat + $ttl,
            'account_id' => self::ACCOUNT_ID,
            'company_id' => self::COMPANY_O,
            'subject_id' => self::ACTOR_ID,
            'active_role_id' => self::ROLE_PRIMARY,
            'actor_kind' => 'human',
            'sibling_policy_epoch' => $crmEpoch,
            'aifina_policy_epoch' => $aifinaEpoch,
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
