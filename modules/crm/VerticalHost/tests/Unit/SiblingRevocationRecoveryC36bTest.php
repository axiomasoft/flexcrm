<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Tests\Unit;

use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Entitlements\EntitlementDecision;
use FlexChassis\Kernel\Entitlements\TariffGatePort;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\VerticalHost\Application\Actions\RevokeSiblingSessionsAction;
use FlexCrm\Modules\VerticalHost\Application\Actions\RevokeSiblingSessionsInput;
use FlexCrm\Modules\VerticalHost\Application\Services\SiblingSsoDelegationService;
use FlexCrm\Modules\VerticalHost\Domain\Contracts\InstalledAppRepository;
use FlexCrm\Modules\VerticalHost\Domain\Entities\AppLifecycleEvent;
use FlexCrm\Modules\VerticalHost\Domain\Entities\InstalledApp;
use FlexCrm\Modules\VerticalHost\Domain\Events\ExternalSessionRevokedV1;
use FlexCrm\Modules\VerticalHost\Domain\ValueObjects\AppCode;
use FlexCrm\Modules\VerticalHost\Domain\ValueObjects\AppLifecycleState;
use FlexCrm\Modules\VerticalHost\Infrastructure\Federation\AiFinaFederatedModule;
use FlexCrm\Modules\VerticalHost\Infrastructure\Federation\ProxymaSiblingGateway;
use FlexCrm\Modules\VerticalHost\Infrastructure\Security\Ed25519SiblingTokenIssuer;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Sdk\ValueObjects\UuidV7 as SdkUuidV7;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class SiblingRevocationRecoveryC36bTest extends TestCase
{
    private const string ACCOUNT_A = '01963a80-7c10-7000-8000-112233445566';
    private const string ACCOUNT_B = '01963a80-7c10-7000-8000-999999999999';
    private const string COMPANY_A = '01963a80-7c10-7000-8000-aabbccddeeff';
    private const string INSTALL_A = '01963a80-7c10-7000-8000-000000000333';
    private const string USER_A = '01963a80-7c10-7000-8000-000000000777';
    private const string ROLE_A = '01963a80-7c10-7000-8000-000000000901';
    private const string SECRET = 'whsec_c36b_test_signing_secret_01';
    private const string TRACEPARENT = '00-0af7651916cd43dd8448eb211c80319c-b7ad6b7169203331-01';

    #[Test]
    public function persists_queued_state_before_io_and_distinguishes_delivered_vs_applied(): void
    {
        /** @var array<string, array<string, mixed>> $store */
        $store = [];
        $observedBeforeSend = null;
        $epochBumps = 0;

        $gateway = new ProxymaSiblingGateway(
            transport: static function (array $req) use (&$store, &$observedBeforeSend): array {
                $id = str_replace('msg_', '', (string) $req['headers']['webhook-id']);
                $observedBeforeSend = $store[$id]['state'] ?? null;

                // HTTP 200 without receiver `applied: true` must stay `delivered_unconfirmed`.
                return ['status' => 200, 'body' => ''];
            },
            webhookSigningSecret: self::SECRET,
        );

        $sso = $this->makeService(
            store: $store,
            epochBumps: $epochBumps,
            webhookSender: static fn (ExternalSessionRevokedV1 $ev): array => $gateway->deliverSessionRevokedWebhook(
                event: $ev,
                deadlineMonotonicNs: 90_000_000_000,
                nowMonotonicNs: 1_000_000_000,
                unixTimestamp: 1_800_000_000,
            ),
        );

        $action = new RevokeSiblingSessionsAction($sso);
        $out = $action->execute(
            new RevokeSiblingSessionsInput('aifina', self::USER_A, 'role_revoked', 6, 2, 1),
            $this->makeContext(self::ACCOUNT_A),
        );

        self::assertSame('queued', $observedBeforeSend);
        self::assertSame(1, $epochBumps);
        self::assertTrue($out->delivered);
        self::assertFalse($out->applied);
        self::assertTrue($out->needsReconciliation);
        self::assertSame('delivered_unconfirmed', $out->deliveryState);
        self::assertSame(1, $out->attempts);
        self::assertNotSame('', $out->eventId);
    }

    #[Test]
    public function recovers_lost_response_via_receipt_read_and_idempotent_retry_without_new_epoch(): void
    {
        /** @var array<string, array<string, mixed>> $store */
        $store = [];
        $epochBumps = 0;
        $sentEvents = [];
        $probeRequests = [];
        $call = 0;

        $gateway = new ProxymaSiblingGateway(
            transport: static function (array $req) use (&$call, &$sentEvents, &$probeRequests): array {
                if ($req['method'] === 'GET') {
                    $probeRequests[] = $req;

                    return ['status' => 404, 'body' => ''];
                }
                $call++;
                $sentEvents[] = json_decode((string) $req['body'], true, 512, JSON_THROW_ON_ERROR);
                if ($call === 1) {
                    throw new RuntimeException('simulated network drop after receiver apply');
                }

                return [
                    'status' => 200,
                    'body' => json_encode([
                        'event_id' => $sentEvents[0]['event_id'],
                        'applied' => true,
                        'duplicate' => true,
                        'status' => 'applied',
                        'affected_grants' => 1,
                        'preserved_newer_grants' => 0,
                    ], JSON_THROW_ON_ERROR),
                ];
            },
            webhookSigningSecret: self::SECRET,
        );

        $sso = $this->makeService(
            store: $store,
            epochBumps: $epochBumps,
            webhookSender: static fn (ExternalSessionRevokedV1 $ev): array => $gateway->deliverSessionRevokedWebhook(
                event: $ev,
                deadlineMonotonicNs: 90_000_000_000,
                nowMonotonicNs: 1_000_000_000,
                unixTimestamp: 1_800_000_000,
            ),
            receiptReader: static fn (ExternalSessionRevokedV1 $ev): array => $gateway->readSessionRevokedReceipt(
                eventId: $ev->eventId,
                deadlineMonotonicNs: 90_000_000_000,
                nowMonotonicNs: 1_000_000_000,
                unixTimestamp: 1_800_000_000,
            ),
        );

        $ctx = $this->makeContext(self::ACCOUNT_A);
        $first = $sso->revokeSessions(
            ctx: $ctx,
            appSlug: 'aifina',
            subjectUserId: self::USER_A,
            reasonCode: 'mapping_revoked',
            minValidAppSeatEpoch: 6,
            minValidRoleEpoch: 1,
            revEpoch: 1,
            mappingVersion: 3,
            assignmentEpoch: 7,
            seatAllocationId: 'seat_s6',
            seatEpoch: 6,
            companyId: self::COMPANY_A,
            activeRoleId: self::ROLE_A,
            aifinaPolicyEpoch: 7,
        );

        self::assertSame('delivery_uncertain', $first['state']);
        self::assertFalse($first['delivered']);
        self::assertFalse($first['applied']);
        self::assertTrue($first['needs_reconciliation']);
        self::assertSame(1, $epochBumps);

        // Operator view shows lost delivery with zero invoice or secret fields.
        $ops = $sso->listOperatorRevocationStatuses($ctx);
        self::assertCount(1, $ops);
        self::assertSame($first['event_id'], $ops[0]['event_id']);
        self::assertTrue($ops[0]['needs_reconciliation']);
        $encodedOps = json_encode($ops, JSON_THROW_ON_ERROR);
        foreach (['invoice', 'amount', 'totalGross', 'paid', 'balance', 'dealUuid', self::SECRET, 'webhook-signature'] as $forbidden) {
            self::assertStringNotContainsString($forbidden, $encodedOps);
        }

        // Foreign account cannot view or retry account A's event.
        $foreignCtx = $this->makeContext(self::ACCOUNT_B);
        self::assertSame([], $sso->listOperatorRevocationStatuses($foreignCtx));
        try {
            (void) $sso->retryRevocationDelivery($foreignCtx, $first['event_id']);
            self::fail('Expected cross-account retry to fail with 404.');
        } catch (DomainProblem $e) {
            self::assertSame(404, $e->httpStatus());
        }

        // Retry sends exact SAME eventId and version payload without bumping app_grant_epoch twice.
        $retried = $sso->retryRevocationDelivery($ctx, $first['event_id']);
        self::assertSame($first['event_id'], $retried['event_id']);
        self::assertSame($first['new_app_grant_epoch'], $retried['new_app_grant_epoch']);
        self::assertSame(1, $epochBumps);
        self::assertSame(2, $retried['attempts']);
        self::assertTrue($retried['applied']);
        self::assertTrue($retried['duplicate']);
        self::assertFalse($retried['needs_reconciliation']);
        self::assertSame('applied', $retried['state']);
        self::assertCount(1, $probeRequests);
        self::assertSame('/federated/v1/webhooks/session-revoked/'.$first['event_id'], $probeRequests[0]['path']);
        self::assertSame($sentEvents[0], $sentEvents[1]);

        // Re-running retry after applied returns stored outcome without sending a third webhook.
        $afterApplied = $sso->retryRevocationDelivery($ctx, $first['event_id']);
        self::assertTrue($afterApplied['applied']);
        self::assertCount(2, $sentEvents);
        self::assertSame(1, $epochBumps);
    }

    #[Test]
    public function reconciles_applied_lost_response_from_get_receipt_and_handles_late_superseded_and_mismatch(): void
    {
        /** @var array<string, array<string, mixed>> $store */
        $store = [];
        $epochBumps = 0;
        $postCount = 0;
        /** @var string $mode */
        $mode = 'timeout';

        $sso = $this->makeService(
            store: $store,
            epochBumps: $epochBumps,
            webhookSender: static function (ExternalSessionRevokedV1 $ev) use (&$postCount, &$mode): array {
                $postCount++;
                if ($mode === 'timeout') {
                    throw new RuntimeException('lost response');
                }
                if ($mode === 'superseded') {
                    return [
                        'delivery_id' => 'msg_'.$ev->eventId,
                        'delivered' => true,
                        'status_code' => 200,
                        'applied' => true,
                        'duplicate' => false,
                        'receipt_status' => 'superseded_by_newer_grant',
                        'receipt_event_id' => $ev->eventId,
                        'affected_grants' => 0,
                        'preserved_newer_grants' => 1,
                    ];
                }
                if ($mode === 'mismatch') {
                    return [
                        'delivery_id' => 'msg_'.$ev->eventId,
                        'delivered' => true,
                        'status_code' => 200,
                        'applied' => true,
                        'duplicate' => false,
                        'receipt_status' => 'applied',
                        'receipt_event_id' => UuidV7::generate(),
                    ];
                }

                return [
                    'delivery_id' => 'msg_'.$ev->eventId,
                    'delivered' => false,
                    'status_code' => 503,
                    'applied' => false,
                ];
            },
            receiptReader: static fn (ExternalSessionRevokedV1 $ev): array => [
                'delivery_id' => 'msg_'.$ev->eventId,
                'delivered' => true,
                'status_code' => 200,
                'applied' => true,
                'duplicate' => false,
                'receipt_status' => 'applied',
                'receipt_event_id' => $ev->eventId,
                'affected_grants' => 1,
                'preserved_newer_grants' => 0,
            ],
        );

        $ctx = $this->makeContext(self::ACCOUNT_A);

        // 1. Timeout followed by GET receipt confirmation -> reconciled with ZERO extra POSTs.
        $ev1 = $sso->revokeSessions($ctx, 'aifina', self::USER_A, 'seat_revoked', 7, 1, 1);
        self::assertSame('delivery_uncertain', $ev1['state']);
        $rec1 = $sso->retryRevocationDelivery($ctx, $ev1['event_id']);
        self::assertSame('applied', $rec1['state']);
        self::assertTrue($rec1['applied']);
        self::assertSame(1, $postCount);

        // 2. Late event superseded after new role grant -> clean non-reconciliation state.
        $mode = 'superseded';
        $ev2 = $sso->revokeSessions($ctx, 'aifina', self::USER_A, 'role_revoked', 6, 2, 1);
        self::assertSame('superseded_by_newer_grant', $ev2['state']);
        self::assertTrue($ev2['applied']);
        self::assertFalse($ev2['needs_reconciliation']);

        // 3. Mismatched receipt event_id fails closed and keeps reconciliation open.
        $mode = 'mismatch';
        $ev3 = $sso->revokeSessions($ctx, 'aifina', self::USER_A, 'app_uninstalled', 6, 1, 1);
        self::assertFalse($ev3['applied']);
        self::assertTrue($ev3['needs_reconciliation']);
        self::assertSame('delivery_uncertain', $ev3['state']);

        // 4. Non-2xx HTTP error records `delivery_failed`.
        $mode = 'http503';
        $ev4 = $sso->revokeSessions($ctx, 'aifina', self::USER_A, 'role_revoked', 6, 2, 1);
        self::assertFalse($ev4['delivered']);
        self::assertFalse($ev4['applied']);
        self::assertTrue($ev4['needs_reconciliation']);
        self::assertSame('delivery_failed', $ev4['state']);
    }

    /**
     * @param array<string, array<string, mixed>> $store
     */
    private function makeService(
        array &$store,
        int &$epochBumps,
        \Closure $webhookSender,
        ?\Closure $receiptReader = null,
    ): SiblingSsoDelegationService {
        $now = new DateTimeImmutable('2026-12-26T12:00:00Z', new DateTimeZone('UTC'));
        $module = new AiFinaFederatedModule();
        $app = new InstalledApp(
            id: self::INSTALL_A,
            accountId: self::ACCOUNT_A,
            appCode: AppCode::fromString('axiomasoft.aifina'),
            slug: 'aifina',
            deliveryTier: 'external_app',
            trustTier: 'first_party_sibling',
            tariffSlot: 'app:accounting',
            companionExternalSlot: null,
            lifecycleState: AppLifecycleState::Active,
            installedVersion: '2.4.0',
            seedChecksumSha256: str_repeat('b', 64),
            manifestSnapshot: $module->readManifestJson(),
            installedBy: self::USER_A,
            installedAt: $now,
            updatedAt: $now,
        );

        $repo = new readonly class($app) implements InstalledAppRepository
        {
            public function __construct(private InstalledApp $app) {}
            public function findBySlug(string $accountId, string $slug): ?InstalledApp
            {
                return $this->app->accountId === $accountId && $this->app->slug === $slug ? $this->app : null;
            }
            public function findByAppCode(string $accountId, string $appCode): ?InstalledApp
            {
                return $this->app->accountId === $accountId && $this->app->appCode->value === $appCode ? $this->app : null;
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
            public function withinRequest(\Closure $work): mixed
            {
                return $work($this);
            }
            public function hasFeature(string $accountId, string $featureKey, bool $write = false, int $minimumEpoch = 1): bool
            {
                return true;
            }
            public function requireFeature(string $accountId, string $featureKey, bool $write = false, int $minimumEpoch = 1): EntitlementDecision
            {
                return new EntitlementDecision($minimumEpoch, false, null);
            }
            public function limitFor(string $accountId, string $quotaKey, bool $write = false, int $minimumEpoch = 1, bool $localEntityCap = false): ?string
            {
                return null;
            }
        };

        /** @var array<string, int> $epochs */
        $epochs = [];
        /** @var array<string, string> $jtiStore */
        $jtiStore = [];

        return new SiblingSsoDelegationService(
            installedApps: $repo,
            tokenIssuer: new Ed25519SiblingTokenIssuer(str_repeat('k', 32)),
            tariffGate: $tariffGate,
            grantEpochReader: static fn (string $k): int => $epochs[$k] ?? 1,
            grantEpochIncrementer: static function (string $k) use (&$epochs, &$epochBumps): int {
                $epochBumps++;
                $epochs[$k] = ($epochs[$k] ?? 1) + 1;

                return $epochs[$k];
            },
            launchJtiStore: static function (string $k, string $n) use (&$jtiStore): void {
                $jtiStore[$k] = $n;
            },
            launchJtiAtomicConsumer: static function (string $k) use (&$jtiStore): ?string {
                if (! isset($jtiStore[$k])) {
                    return null;
                }
                $v = $jtiStore[$k];
                unset($jtiStore[$k]);

                return $v;
            },
            revocationWebhookSender: $webhookSender,
            clock: static fn (): DateTimeImmutable => $now,
            revocationStateStore: static function (string $eventId, array $record) use (&$store): void {
                $store[$eventId] = $record;
            },
            revocationStateReader: static function (string $eventId) use (&$store): ?array {
                return $store[$eventId] ?? null;
            },
            revocationStateLister: static function (?string $accountId) use (&$store): array {
                return array_values(array_filter(
                    $store,
                    static fn (array $r): bool => $accountId === null || ($r['account_id'] ?? null) === $accountId,
                ));
            },
            revocationReceiptReader: $receiptReader,
        );
    }

    private function makeContext(string $accountId): OperationContext
    {
        return new OperationContext(
            accountId: SdkUuidV7::fromString($accountId),
            activeCompanyId: SdkUuidV7::fromString(self::COMPANY_A),
            companyMode: 'single',
            visibleCompanyIds: [self::COMPANY_A],
            actorUserId: SdkUuidV7::fromString(self::USER_A),
            activeRoleId: SdkUuidV7::fromString(self::ROLE_A),
            orgScopeLtree: 'root.hq',
            licensedAppSlots: ['app:accounting'],
            policyEpoch: 4,
            operationId: SdkUuidV7::fromString(UuidV7::generate()),
            idempotencyKey: 'idem-'.UuidV7::generate(),
            traceparent: self::TRACEPARENT,
            deadlineMonotonicNs: 90_000_000_000,
            channel: 'rest',
            callerCell: null,
        );
    }
}
