<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Tests\Unit;

use DateTimeImmutable;
use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Kernel\Entitlements\EntitlementDecision;
use FlexChassis\Kernel\Entitlements\TariffGatePort;
use FlexChassis\Kernel\Scope\SchemaSearchPath;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\Access\Contracts\AccessPipelinePort;
use FlexCrm\Modules\Access\Contracts\FieldPolicyEnforcerPort;
use FlexCrm\Modules\Access\Contracts\PreparedAuthorization;
use FlexCrm\Modules\Access\Contracts\ResolvedFieldPolicy;
use FlexCrm\Modules\Sales\Application\Analytics\Ports\AnalyticsRepository;
use FlexCrm\Modules\Sales\Application\Health\Actions\CreateHealthOverrideAction;
use FlexCrm\Modules\Sales\Application\Health\Actions\ReadAccountHealthAction;
use FlexCrm\Modules\Sales\Application\Health\Ports\AccountHealthRepository;
use FlexCrm\Modules\Sales\Application\Request\Ports\ConversionRepository;
use FlexCrm\Modules\Sales\Application\Stage\Ports\SalesRecordRepository;
use FlexCrm\Modules\Sales\Application\Stage\Services\SalesCommandReplay;
use FlexCrm\Modules\Sales\Application\Timeline\Services\TimelineAccess;
use FlexCrm\Modules\Sales\Application\Wakeups\Actions\SweepRelationsAction;
use FlexCrm\Modules\Sales\Application\Wakeups\Ports\CrmWakeupRepository;
use FlexCrm\Modules\Sales\Application\Wakeups\Ports\RelationsSweepPort;
use FlexCrm\Modules\Sales\Application\Wakeups\Services\CrmWakeupHandler;
use FlexCrm\Modules\Sales\Application\Wakeups\Services\CrmWakeupHandlerFactory;
use FlexCrm\Modules\Sales\Contracts\CrmRecordRepository;
use FlexCrm\Modules\Sales\Contracts\IdempotencyRepository;
use FlexCrm\Modules\Sales\Domain\Health\HealthScores;
use FlexCrm\Modules\Sales\Infrastructure\Persistence\Repositories\PgAccountHealthRepository;
use FlexCrm\Modules\Organization\Contracts\SignedSnapshotVerifierInterface;
use FlexCrm\Modules\Tasks\Contracts\WakeupContext;
use FlexCrm\Modules\Tasks\Contracts\WakeupPort;
use FlexCrm\Modules\Tasks\Domain\Wakeup\WakeupOutcome;
use FlexCrm\Modules\Tasks\Domain\Wakeup\WakeupSchedule;
use FlexCrm\Modules\Tasks\Domain\Wakeup\WakeupTypeRegistry;
use Illuminate\Database\ConnectionInterface;
use PHPUnit\Framework\TestCase;
use stdClass;

final class AccountHealthGateTest extends TestCase
{
    private const string ACCOUNT = '019bb366-5a00-7000-8000-000000000010';
    private const string COMPANY = '019bb366-5a00-7000-8000-000000000001';
    private const string RECORD = '019bb366-5a00-7000-8000-000000000002';
    private const string ACTOR = '019bb366-5a00-7000-8000-000000000003';

    public function testTariffDeniesHealthForCompanyOwnerAndSuperAdmin(): void
    {
        foreach (['company_owner', 'super_admin'] as $role) {
            [$access, $records, $db] = $this->preparedContext($role, ['company_id' => self::COMPANY]);
            $tariffs = $this->createMock(TariffGatePort::class);
            $tariffs->expects(self::once())->method('requireFeature')->with(self::ACCOUNT, 'crm.account_health.enabled', false, 1)
                ->willThrowException(new WireError('tariff_feature_disabled', 403, 'Disabled.'));
            $action = new ReadAccountHealthAction($access, $this->createStub(FieldPolicyEnforcerPort::class),
                new TimelineAccess($access, $db, $records, $this->createStub(SalesRecordRepository::class)),
                $this->createStub(AccountHealthRepository::class), $tariffs);
            try {
                $action->execute(self::RECORD);
                self::fail('Disabled account health must be rejected.');
            } catch (WireError $error) {
                self::assertSame(403, $error->status);
                self::assertSame('tariff_feature_disabled', $error->errorCode);
            }
        }
    }

    public function testTariffDeniesHealthOverrideWriteForCompanyOwnerAndSuperAdmin(): void
    {
        foreach (['company_owner', 'super_admin'] as $role) {
            [$access, $records, $db] = $this->preparedContext($role, ['company_id' => self::COMPANY]);
            $tariffs = $this->createMock(TariffGatePort::class);
            $tariffs->expects(self::once())->method('requireFeature')->with(self::ACCOUNT, 'crm.account_health.enabled', true, 1)
                ->willThrowException(new WireError('tariff_feature_disabled', 403, 'Disabled.'));
            $action = new CreateHealthOverrideAction(
                $access,
                new TimelineAccess($access, $db, $records, $this->createStub(SalesRecordRepository::class)),
                $this->createStub(AccountHealthRepository::class),
                $tariffs,
                $this->createStub(WakeupPort::class),
                new SalesCommandReplay(
                    $this->createStub(ConversionRepository::class),
                    $this->createStub(IdempotencyRepository::class),
                ),
            );
            try {
                $action->execute(self::RECORD, 80, 'healthy', 'Manual override', new DateTimeImmutable('+7 days'), [
                    'key' => self::RECORD,
                    'hash' => 'jcs-sha256-v1:'.str_repeat('0', 64),
                ]);
                self::fail('Disabled account health override must be rejected.');
            } catch (WireError $error) {
                self::assertSame(403, $error->status);
                self::assertSame('tariff_feature_disabled', $error->errorCode);
            }
        }
    }

    public function testAccountHealthRecalcReturnsObsoleteWhenFeatureDisabled(): void
    {
        $health = $this->createMock(AccountHealthRepository::class);
        $health->expects(self::once())->method('isFeatureEnabled')->with(self::anything(), self::ACCOUNT, 'crm.account_health.enabled')->willReturn(false);
        $health->expects(self::never())->method('refresh');
        $handler = $this->healthHandler($health);

        self::assertSame(WakeupOutcome::Obsolete, $handler->handle($this->createStub(ConnectionInterface::class), $this->scope(), $this->healthLease()));
    }

    public function testAccountHealthRecalcFailsClosedWhenEntitlementUnverifiableOrStale(): void
    {
        $health = $this->createMock(AccountHealthRepository::class);
        $health->expects(self::once())->method('isFeatureEnabled')->willThrowException(new WireError('entitlement_stale', 503, 'Stale.', true));
        $health->expects(self::never())->method('refresh');
        $handler = $this->healthHandler($health);

        $this->expectException(WireError::class);
        $handler->handle($this->createStub(ConnectionInterface::class), $this->scope(), $this->healthLease());
    }

    public function testAccountHealthRecalcRefreshesScoresWhenFeatureEnabled(): void
    {
        $health = $this->createMock(AccountHealthRepository::class);
        $health->expects(self::once())->method('isFeatureEnabled')->with(self::anything(), self::ACCOUNT, 'crm.account_health.enabled')->willReturn(true);
        $health->expects(self::once())->method('refresh')->with(
            self::anything(),
            self::COMPANY,
            self::RECORD,
            self::callback(static fn (HealthScores $scores): bool => $scores->engagement === 90 && $scores->score() === 80),
        );
        $handler = $this->healthHandler($health);

        self::assertSame(WakeupOutcome::Done, $handler->handle($this->createStub(ConnectionInterface::class), $this->scope(), $this->healthLease()));
    }

    public function testPgAccountHealthRepositoryVerifiesSignedEntitlementSnapshotFailClosed(): void
    {
        $dbMissing = $this->createStub(ConnectionInterface::class);
        $dbMissing->method('selectOne')->willReturn(null);
        $verifier = $this->createStub(SignedSnapshotVerifierInterface::class);
        $repo = new PgAccountHealthRepository($verifier);
        try {
            $repo->isFeatureEnabled($dbMissing, self::ACCOUNT, 'crm.account_health.enabled');
            self::fail('Missing entitlement snapshot must fail closed.');
        } catch (WireError $error) {
            self::assertSame(403, $error->status);
            self::assertSame('entitlement_unverifiable', $error->errorCode);
        }

        $row = (object) ['payload_jcs' => '{}', 'key_id' => 'k1', 'ed25519_sig' => str_repeat('a', 128)];
        $dbValid = $this->createStub(ConnectionInterface::class);
        $dbValid->method('selectOne')->willReturn($row);
        $staleClaims = (object) [
            'issued_at' => (new DateTimeImmutable('-10 minutes'))->format('Y-m-d\TH:i:sP'),
            'expires_at' => (new DateTimeImmutable('-1 minute'))->format('Y-m-d\TH:i:sP'),
            'features' => (object) ['crm.account_health.enabled' => true],
        ];
        $verifierStale = $this->createStub(SignedSnapshotVerifierInterface::class);
        $verifierStale->method('verify')->willReturn($staleClaims);
        try {
            (new PgAccountHealthRepository($verifierStale))->isFeatureEnabled($dbValid, self::ACCOUNT, 'crm.account_health.enabled');
            self::fail('Expired entitlement snapshot must fail closed.');
        } catch (WireError $error) {
            self::assertSame(503, $error->status);
            self::assertSame('entitlement_stale', $error->errorCode);
        }

        $freshVerifier = $this->createStub(SignedSnapshotVerifierInterface::class);
        $freshVerifier->method('verify')->willReturn((object) [
            'issued_at' => (new DateTimeImmutable('-1 minute'))->format('Y-m-d\TH:i:sP'),
            'expires_at' => (new DateTimeImmutable('+4 minutes'))->format('Y-m-d\TH:i:sP'),
            'features' => (object) ['crm.account_health.enabled' => true],
        ]);
        self::assertTrue((new PgAccountHealthRepository($freshVerifier))->isFeatureEnabled($dbValid, self::ACCOUNT, 'crm.account_health.enabled'));

        // Keep EntitlementDecision autoloaded/verified alongside TariffGatePort contract.
        $decision = new EntitlementDecision(1, false);
        self::assertSame(1, $decision->policyEpoch);
    }

    /** @param array<string, mixed> $record
     * @return array{AccessPipelinePort, CrmRecordRepository, ScopedDatabasePort}
     */
    private function preparedContext(string $role, array $record): array
    {
        $policy = ResolvedFieldPolicy::resolve([], []);
        $auth = new PreparedAuthorization(new stdClass(), self::ACCOUNT, self::COMPANY, self::ACTOR,
            'user', self::ACTOR, self::ACTOR, $role, self::ACTOR, self::ACTOR, 1, 1, 1, 1, 1, 1,
            'crm.deal.view', $policy);
        $access = $this->createMock(AccessPipelinePort::class);
        $access->method('prepare')->willReturn($auth);
        $access->expects(self::never())->method('execute');
        $db = $this->createStub(ScopedDatabasePort::class);
        $db->method('run')->willReturnCallback(static fn (callable $read): mixed => $read());
        $records = $this->createStub(CrmRecordRepository::class);
        $records->method('find')->willReturn($record);

        return [$access, $records, $db];
    }

    private function healthHandler(AccountHealthRepository $health): CrmWakeupHandler
    {
        return (new CrmWakeupHandlerFactory(
            $this->createStub(CrmWakeupRepository::class),
            $this->createStub(AnalyticsRepository::class),
            new SweepRelationsAction($this->createStub(RelationsSweepPort::class)),
            $health,
        ))->make(WakeupTypeRegistry::AccountHealthRecalc);
    }

    private function scope(): ScopeContext
    {
        return new ScopeContext('flexcrm', self::ACCOUNT, 'inc-1', self::COMPANY, ScopeMode::Scoped,
            [self::COMPANY], self::ACTOR, self::ACTOR, SchemaSearchPath::from(['crm', 'pg_temp']), scopeGucNoun: 'company');
    }

    private function healthLease(): WakeupContext
    {
        return new WakeupContext(
            self::ACTOR,
            self::COMPANY,
            new WakeupSchedule(WakeupTypeRegistry::AccountHealthRecalc, 'health:'.self::RECORD, 'company', self::RECORD,
                new DateTimeImmutable('2026-05-01T12:00:00Z'),
                (object) ['engagement_score' => 90, 'pipeline_velocity_score' => 80, 'service_friction_score' => 70, 'commercial_payment_score' => 80]),
            'worker-1',
            'lease-1',
            new DateTimeImmutable('+1 minute'),
            1,
            0.0,
        );
    }
}
