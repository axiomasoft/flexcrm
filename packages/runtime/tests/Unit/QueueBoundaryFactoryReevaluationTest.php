<?php

declare(strict_types=1);

namespace FlexChassis\Runtime\Tests;

use Closure;
use FlexChassis\Runtime\ConnectionHygiene;
use FlexChassis\Runtime\FileSecrets;
use FlexChassis\Runtime\QueueContextBoundary;
use FlexChassis\Runtime\QueueRegistry;
use FlexChassis\Runtime\Tenancy\QueueBoundaryFactory;
use FlexChassis\Runtime\Tenancy\RecoveryGenerationFence;
use Illuminate\Database\DatabaseManager;
use LogicException;
use PHPUnit\Framework\TestCase;
use Tenant\Contracts\Runtime\TenantRuntime;
use Tenant\Data\Context\ContextState;
use Tenant\Data\Context\IsolationContext;
use Tenant\Data\Context\IsolationIdentity;
use Tenant\Data\Context\ProfileRef;
use Tenant\Data\Context\Purpose;
use Tenant\Data\Context\Selection;
use Tenant\Data\Runtime\FrameToken;
use Tenant\Data\Verification\BindingExpectation;
use Tenant\Enums\ContextKind;
use Tenant\Enums\IsolationMode;
use Tenant\Exceptions\Context\ContextDenied;
use Throwable;

final class QueueBoundaryFactoryReevaluationTest extends TestCase
{
    private const string GEN_A = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const string GEN_B = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    private string $directory;
    private ConnectionHygiene $hygiene;
    private QueueRegistry $registry;
    private QueueContextBoundary $boundary;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/queue-c10-'.bin2hex(random_bytes(8));
        mkdir($this->directory, 0700);
        file_put_contents($this->directory.'/queue-hmac.json', json_encode([
            'active' => 'current',
            'keys' => ['current' => base64_encode(str_repeat('k', 32))],
        ], JSON_THROW_ON_ERROR));

        $db = $this->createStub(DatabaseManager::class);
        $db->method('getConnections')->willReturn([]);
        $this->hygiene = new ConnectionHygiene($db);
        $this->registry = new QueueRegistry(new FileSecrets($this->directory), $this->hygiene);
        $this->boundary = new QueueContextBoundary($this->registry, $this->hygiene);
    }

    protected function tearDown(): void
    {
        @unlink($this->directory.'/queue-hmac.json');
        @rmdir($this->directory);
    }

    public function testRestartAfterCommitPreventsDuplicateWriteAndIsolatesNextTenant(): void
    {
        $runtime = $this->fakeRuntime();
        $activeGen = self::GEN_A;
        $outcomes = [];
        $writes = ['A' => 0, 'B' => 0];
        $reconciliations = [];
        $seenInB = null;
        $leakedA = false;

        $factory = new QueueBoundaryFactory($this->registry, $runtime, static function () use (&$activeGen): string {
            return $activeGen;
        });

        $versions = ['binding_version' => 12, 'placement_epoch' => 4, 'policy_epoch' => 6, 'staff_epoch' => 9];
        $factory->registerReevaluated(
            'tenant.i4.op',
            static fn (array $payload): Selection => Selection::tenant(
                new IsolationIdentity('account', (string) $payload['tenant_ref']),
                new ProfileRef('laravel-scoped', 1),
                [],
                new BindingExpectation('pg:'.$payload['tenant_ref'], 'inc-1', '12'),
            ),
            static function (array $payload) use (&$outcomes, &$writes, &$seenInB, &$leakedA, $runtime): string {
                $tenant = (string) $payload['tenant_ref'];
                $op = (string) ($payload['operation_ref'] ?? $payload['idempotency_key']);
                if ($tenant === 'B') {
                    $seenInB = $runtime->current()->context?->identity->id;
                    $leakedA = $leakedA || ($seenInB === 'A');
                }
                $writes[$tenant]++;
                $result = "committed:{$tenant}:{$op}";
                $outcomes[$op] = ['status' => 'committed', 'result' => $result];

                return $result;
            },
            static function (string $op) use (&$outcomes): ?array {
                return $outcomes[$op] ?? null;
            },
            static function (array $entry) use (&$reconciliations): void {
                $reconciliations[] = $entry;
            },
            static fn (): array => $versions,
        );

        $envA = $this->registry->seal(
            'tenant.i4.op',
            QueueBoundaryFactory::envelopePayload('op-A-1', self::GEN_A, $versions, ['tenant_ref' => 'A']),
        );

        // First execution commits A.
        self::assertSame('committed:A:op-A-1', $this->boundary->run($envA));
        self::assertSame(1, $writes['A']);
        self::assertSame(ContextKind::Missing, $runtime->current()->kind);

        // Simulated restart between commit and response receipt: redeliver same envelope.
        self::assertSame('committed:A:op-A-1', $this->boundary->run($envA));
        self::assertSame(1, $writes['A'], 'Restart after commit must not produce a second write.');
        self::assertSame([], $reconciliations);

        // Next job B on the same worker process is isolated from A.
        $activeGen = self::GEN_B;
        $envB = $this->registry->seal(
            'tenant.i4.op',
            QueueBoundaryFactory::envelopePayload('op-B-1', self::GEN_B, $versions, ['tenant_ref' => 'B']),
        );
        self::assertSame('committed:B:op-B-1', $this->boundary->run($envB));
        self::assertSame(1, $writes['B']);
        self::assertSame('B', $seenInB);
        self::assertFalse($leakedA);
        self::assertSame(ContextKind::Missing, $runtime->current()->kind);
    }

    public function testRevokedAccessAndSingleVersionDriftRecordOperatorReconciliationWithoutSideEffects(): void
    {
        $runtime = $this->fakeRuntime();
        $activeGen = self::GEN_A;
        $revoked = true;
        $currentVersions = ['binding_version' => 12, 'placement_epoch' => 4, 'policy_epoch' => 6, 'staff_epoch' => 9];
        $writes = 0;
        $reconciliations = [];

        $factory = new QueueBoundaryFactory($this->registry, $runtime, static function () use (&$activeGen): string {
            return $activeGen;
        });

        $factory->registerReevaluated(
            'tenant.i4.deny',
            static function (array $payload) use (&$revoked): Selection {
                if ($revoked && $payload['tenant_ref'] === 'A') {
                    throw new ContextDenied();
                }

                return Selection::tenant(
                    new IsolationIdentity('account', (string) $payload['tenant_ref']),
                    new ProfileRef('laravel-scoped', 1),
                    [],
                    new BindingExpectation('pg:'.$payload['tenant_ref'], 'inc-1', '12'),
                );
            },
            static function () use (&$writes): string {
                $writes++;

                return 'should-not-run';
            },
            static fn (): ?array => null,
            static function (array $entry) use (&$reconciliations): void {
                $reconciliations[] = $entry;
            },
            static function () use (&$currentVersions): array {
                return $currentVersions;
            },
        );

        $envA = $this->registry->seal(
            'tenant.i4.deny',
            QueueBoundaryFactory::envelopePayload('op-revoked-A', self::GEN_A, $currentVersions, ['tenant_ref' => 'A']),
        );

        // 1. Revoked access before execution.
        try {
            $this->boundary->run($envA);
            self::fail('Revoked job must be rejected.');
        } catch (ContextDenied) {
        }
        self::assertSame(0, $writes);
        self::assertCount(1, $reconciliations);
        self::assertSame('access_revoked', $reconciliations[0]['reason']);
        self::assertSame('op-revoked-A', $reconciliations[0]['operation_ref']);
        self::assertSame(ContextKind::Missing, $runtime->current()->kind);

        // 2. Restore access, drift only policy_epoch 6 -> 7.
        $revoked = false;
        $currentVersions['policy_epoch'] = 7;
        try {
            $this->boundary->run($envA);
            self::fail('Version drift must be rejected.');
        } catch (ContextDenied) {
        }
        self::assertSame(0, $writes);
        self::assertCount(2, $reconciliations);
        self::assertSame('version_mismatch', $reconciliations[1]['reason']);
        self::assertSame('policy_epoch', $reconciliations[1]['mismatched_field']);
        self::assertSame(6, $reconciliations[1]['expected']);
        self::assertSame(7, $reconciliations[1]['actual']);

        // 3. Recovery generation drift records fenced_recovery_generation once.
        $currentVersions['policy_epoch'] = 6;
        $activeGen = self::GEN_B;
        try {
            $this->boundary->run($envA);
            self::fail('Fenced recovery generation must be rejected.');
        } catch (RecoveryGenerationFence) {
        }
        self::assertSame(0, $writes);
        self::assertCount(3, $reconciliations);
        self::assertSame('fenced_recovery_generation', $reconciliations[2]['reason']);
        self::assertSame('op-revoked-A', $reconciliations[2]['operation_ref']);
        self::assertSame(ContextKind::Missing, $runtime->current()->kind);
    }

    public function testUncertainPriorOutcomeAndLegacyIdempotencyKeyAndRollbackCompatibility(): void
    {
        $runtime = $this->fakeRuntime();
        $reconciliations = [];
        $writes = 0;

        $factory = new QueueBoundaryFactory($this->registry, $runtime, static fn (): string => self::GEN_A);
        $factory->registerReevaluated(
            'tenant.i4.uncertain',
            static fn (): Selection => Selection::tenant(
                new IsolationIdentity('account', 'A'),
                new ProfileRef('laravel-scoped', 1),
                [],
                new BindingExpectation('pg:A', 'inc-1', '12'),
            ),
            static function () use (&$writes): string {
                $writes++;

                return 'new-write';
            },
            static fn (string $op): ?array => $op === 'legacy-idem-1' ? ['status' => 'uncertain'] : null,
            static function (array $entry) use (&$reconciliations): void {
                $reconciliations[] = $entry;
            },
        );

        // Legacy payload preserving idempotency_key triggers uncertain outcome reconciliation (no blind retry).
        $legacyEnv = $this->registry->seal('tenant.i4.uncertain', [
            'idempotency_key' => 'legacy-idem-1',
            'recovery_generation' => self::GEN_A,
        ]);
        try {
            $this->boundary->run($legacyEnv);
            self::fail('Uncertain prior outcome must require reconciliation.');
        } catch (LogicException) {
        }
        self::assertSame(0, $writes);
        self::assertCount(1, $reconciliations);
        self::assertSame('outcome_reconciliation_required', $reconciliations[0]['reason']);
        self::assertSame('legacy-idem-1', $reconciliations[0]['operation_ref']);

        // Missing operation key fails closed.
        $noKeyEnv = $this->registry->seal('tenant.i4.uncertain', [
            'recovery_generation' => self::GEN_A,
        ]);
        try {
            $this->boundary->run($noKeyEnv);
            self::fail('Job without operation key must be rejected.');
        } catch (ContextDenied) {
        }
        self::assertSame(0, $writes);
        self::assertSame('missing_operation_key', $reconciliations[1]['reason']);

        // Legacy 3-argument register() remains compatible for rollback.
        $factory->register(
            'tenant.i4.legacy',
            static fn (): Selection => Selection::tenant(
                new IsolationIdentity('account', 'A'),
                new ProfileRef('laravel-scoped', 1),
                [],
                new BindingExpectation('pg:A', 'inc-1', '12'),
            ),
            static fn (array $payload): string => 'legacy:'.$payload['operation_ref'],
        );
        $rollbackEnv = $this->registry->seal('tenant.i4.legacy', [
            'operation_ref' => 'legacy-idem-1',
            'recovery_generation' => self::GEN_A,
        ]);
        self::assertSame('legacy:legacy-idem-1', $this->boundary->run($rollbackEnv));
        self::assertSame(ContextKind::Missing, $runtime->current()->kind);
    }

    private function fakeRuntime(): TenantRuntime
    {
        return new class implements TenantRuntime
        {
            private ContextState $state;

            public function __construct()
            {
                $this->state = ContextState::missing();
            }

            public function current(): ContextState
            {
                return $this->state;
            }

            public function enter(Selection $selection, Purpose $purpose): FrameToken
            {
                throw new LogicException('Not used.');
            }

            public function restore(FrameToken $token): void
            {
                throw new LogicException('Not used.');
            }

            public function run(Selection $selection, Purpose $purpose, Closure $callback): mixed
            {
                $previous = $this->state;
                $identity = $selection->identity ?? throw new ContextDenied();
                $binding = $selection->expectedBinding ?? throw new ContextDenied();
                $context = new IsolationContext(
                    IsolationMode::Tenant,
                    $identity,
                    $selection->expectedProfile,
                    $binding,
                );
                $this->state = ContextState::active($context);
                try {
                    return $callback($this->state);
                } finally {
                    $this->state = $previous;
                }
            }
        };
    }
}
