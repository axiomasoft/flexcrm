<?php

declare(strict_types=1);

namespace FlexChassis\Runtime\Tests;

use FlexChassis\Runtime\ConnectionHygiene;
use FlexChassis\Runtime\Tenancy\ActiveScopeFrame;
use FlexChassis\Runtime\Tenancy\RecoveryGenerationFence;
use FlexChassis\Runtime\Tenancy\ScopeFacility;
use Illuminate\Container\Container;
use Illuminate\Database\DatabaseManager;
use PHPUnit\Framework\TestCase;
use Tenant\Contracts\Context\FacetAccess;
use Tenant\Contracts\Runtime\FrameState;
use Tenant\Contracts\Runtime\PhaseContext;
use Tenant\Contracts\Runtime\RestoreContext;
use Tenant\Data\Composition\CapabilityId;
use Tenant\Data\Context\ContextState;
use Tenant\Data\Context\IsolationContext;
use Tenant\Data\Context\IsolationIdentity;
use Tenant\Data\Context\ProfileRef;
use Tenant\Data\Verification\BindingExpectation;
use Tenant\Enums\IsolationMode;
use Tenant\Exceptions\Runtime\RuntimePoisoned;
use Tenant\Laravel\Data\ResourceDescriptor;

/**
 * Mandatory regression suite for Bug #12:
 * - Sequential and nested prepare() -> activate() -> restore() -> verify() calls on a SINGLE
 *   ScopeFacility instance execute with zero readonly property mutations and accurately restore
 *   previous ActiveScopeFrame instances.
 */
final class ScopeFacilityReentrancyTest extends TestCase
{
    private const string BINDING_KEY = 'app.tenancy.active_scope';

    public function testSequentialAndNestedFramesReuseSingleScopeFacilityInstanceCleanly(): void
    {
        $app = new Container();
        $db = $this->createStub(DatabaseManager::class);
        $db->method('getConnections')->willReturn([]);
        $hygiene = new ConnectionHygiene($db);

        $validatedIds = [];
        $facility = new ScopeFacility(
            app: $app,
            hygiene: $hygiene,
            activeBindingKey: self::BINDING_KEY,
            validateIsolation: static function (IsolationContext $isolation) use (&$validatedIds): void {
                $validatedIds[] = $isolation->identity->id;
            },
        );

        $genA = str_repeat('a', 32);
        $genB = str_repeat('b', 32);
        $genC = str_repeat('c', 32);

        [$phaseA, $restoreA, $stateA] = $this->makeFrameArgs('0194f3a0-0001-7000-8000-000000000001', $genA);
        [$phaseB, $restoreB, $stateB] = $this->makeFrameArgs('0194f3a0-0002-7000-8000-000000000002', $genB);
        [$phaseC, $restoreC, $stateC] = $this->makeFrameArgs('0194f3a0-0003-7000-8000-000000000003', $genC);

        // 1. Enter outer frame A
        $facility->prepare($phaseA, $stateA);
        $facility->activate($phaseA, $stateA);

        $frameA = $app->make(self::BINDING_KEY);
        self::assertInstanceOf(ActiveScopeFrame::class, $frameA);
        self::assertSame('0194f3a0-0001-7000-8000-000000000001', $frameA->isolation->identity->id);
        self::assertSame($genA, $frameA->recoveryGeneration);

        // 2. Enter nested frame B on the EXACT SAME ScopeFacility instance (no readonly mutation error!)
        $facility->prepare($phaseB, $stateB);
        $facility->activate($phaseB, $stateB);

        $frameB = $app->make(self::BINDING_KEY);
        self::assertInstanceOf(ActiveScopeFrame::class, $frameB);
        self::assertSame('0194f3a0-0002-7000-8000-000000000002', $frameB->isolation->identity->id);
        self::assertSame($genB, $frameB->recoveryGeneration);

        // 3. Restore + verify nested frame B -> outer frame A must be restored identically
        $facility->restore($restoreB, $stateB);
        $facility->verify($restoreB, $stateB);
        self::assertSame($frameA, $app->make(self::BINDING_KEY));

        // 4. Restore + verify outer frame A -> container binding must be cleared
        $facility->restore($restoreA, $stateA);
        $facility->verify($restoreA, $stateA);
        self::assertFalse($app->bound(self::BINDING_KEY));

        // 5. Subsequent sequential frame C on the same ScopeFacility instance also succeeds
        $facility->prepare($phaseC, $stateC);
        $facility->activate($phaseC, $stateC);
        $frameC = $app->make(self::BINDING_KEY);
        self::assertInstanceOf(ActiveScopeFrame::class, $frameC);
        self::assertSame($genC, $frameC->recoveryGeneration);

        $facility->restore($restoreC, $stateC);
        $facility->verify($restoreC, $stateC);
        self::assertFalse($app->bound(self::BINDING_KEY));

        self::assertSame([
            '0194f3a0-0001-7000-8000-000000000001',
            '0194f3a0-0002-7000-8000-000000000002',
            '0194f3a0-0003-7000-8000-000000000003',
        ], $validatedIds);
    }

    public function testBindingFacetCannotStandInForTheDatabase(): void
    {
        $app = new Container();
        $facility = new ScopeFacility($app, new ConnectionHygiene($this->createStub(DatabaseManager::class)),
            self::BINDING_KEY, static function (): void {});
        [$phase, , $state] = $this->makeFrameArgs('0194f3a0-0001-7000-8000-000000000001', str_repeat('a', 32));
        $missing = $this->createMock(PhaseContext::class);
        $missing->method('candidate')->willReturn($phase->candidate());
        $missing->expects(self::once())->method('require')->with(new CapabilityId('tenant:database'))
            ->willThrowException(new \OutOfBoundsException());
        $this->expectException(\OutOfBoundsException::class);
        $facility->prepare($missing, $state);
    }

    public function testMismatchedRecoveryGenerationIsFencedAndVerifyDetectsTamperedRestore(): void
    {
        $app = new Container();
        $db = $this->createStub(DatabaseManager::class);
        $db->method('getConnections')->willReturn([]);
        $facility = new ScopeFacility($app, new ConnectionHygiene($db), self::BINDING_KEY, static function (): void {});

        [$badPhase, , $badState] = $this->makeFrameArgs(
            '0194f3a0-0001-7000-8000-000000000001',
            str_repeat('a', 32),
            signedGeneration: str_repeat('f', 32),
        );
        try {
            $facility->prepare($badPhase, $badState);
            self::fail('Expected RecoveryGenerationFence.');
        } catch (RecoveryGenerationFence) {
            $this->addToAssertionCount(1);
        }

        [$phase, $restore, $state] = $this->makeFrameArgs('0194f3a0-0001-7000-8000-000000000001', str_repeat('d', 32));
        $facility->prepare($phase, $state);
        $facility->activate($phase, $state);
        $tampered = $app->make(self::BINDING_KEY);
        $facility->restore($restore, $state);

        // Re-inject leaked instance before verify() -> RuntimePoisoned!
        $app->instance(self::BINDING_KEY, $tampered);
        $this->expectException(RuntimePoisoned::class);
        $facility->verify($restore, $state);
    }

    /**
     * @return array{0: PhaseContext, 1: RestoreContext, 2: FrameState}
     */
    private function makeFrameArgs(string $accountId, string $generation, ?string $signedGeneration = null): array
    {
        $binding = new BindingExpectation('pg:'.$accountId, $accountId, '1');
        $isolation = new IsolationContext(
            IsolationMode::Tenant,
            new IsolationIdentity('account', $accountId),
            new ProfileRef('tenant', 1),
            $binding,
        );
        $candidate = ContextState::active($isolation);
        $resource = new ResourceDescriptor(
            ['driver' => 'pgsql', 'database' => 'acc_test', 'username' => 'cell_runtime'],
            $accountId.':',
            '/tenant/'.$accountId,
            '/tenant/'.$accountId,
            '/tenant/'.$accountId,
            [
                'recovery_generation' => $generation,
                'signed_route' => ['recovery_generation' => $signedGeneration ?? $generation],
            ],
        );

        $phase = new class($candidate, $resource) implements PhaseContext {
            public function __construct(
                private readonly ContextState $candidate,
                private readonly ResourceDescriptor $resource,
            ) {}

            public function candidate(): ContextState
            {
                return $this->candidate;
            }

            public function require(CapabilityId $id): FacetAccess
            {
                return $this->resource;
            }
        };

        $restore = new class($resource) implements RestoreContext {
            public function __construct(private readonly ResourceDescriptor $resource) {}

            public function previous(): ContextState
            {
                return ContextState::central();
            }

            public function require(CapabilityId $id): FacetAccess
            {
                return $this->resource;
            }
        };

        $state = new class implements FrameState {
            /** @var array<string, mixed> */
            private array $bag = [];

            public function put(string $key, mixed $value): void
            {
                $this->bag[$key] = $value;
            }

            public function get(string $key): mixed
            {
                return $this->bag[$key] ?? null;
            }
        };

        return [$phase, $restore, $state];
    }
}
