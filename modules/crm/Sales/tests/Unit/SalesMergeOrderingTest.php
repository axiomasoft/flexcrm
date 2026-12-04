<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Tests\Unit;

use FlexChassis\Kernel\Events\DomainEvent;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Sales\Application\Actions\MergeSalesEntitiesAction;
use FlexCrm\Modules\Sales\Application\Actions\MergeSalesEntitiesInput;
use FlexCrm\Modules\Sales\Application\Services\DeduplicationMergeService;
use FlexCrm\Modules\Sales\Domain\Contracts\DuplicateFinder;
use FlexCrm\Modules\Sales\Domain\Events\EntityMergedEvent;
use FlexCrm\Modules\Sales\Infrastructure\Persistence\Pg\PgDuplicateFinder;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Sdk\ValueObjects\UuidV7 as SdkUuidV7;
use Illuminate\Database\ConnectionInterface;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/bootstrap.php';

final class SalesMergeOrderingTest extends TestCase
{
    public function testMergeLocksAscendingUuidsWritesRedirectAndEmitsCoreEntityMergedV1(): void
    {
        $ctx = $this->makeContext();
        $lowUuid = '0194f3a0-0001-7000-8000-000000000001';
        $highUuid = '0194f3a0-9999-7000-8000-000000000099';

        // Pass highUuid as source and lowUuid as target to verify ascending lock order [lowUuid, highUuid]
        $finder = new SpyDuplicateFinder([
            $highUuid => ['id' => $highUuid, 'version' => 1, 'merged_into_id' => null],
            $lowUuid => ['id' => $lowUuid, 'version' => 2, 'merged_into_id' => null],
        ]);

        $service = new DeduplicationMergeService($finder);
        $action = new MergeSalesEntitiesAction($service);

        $dryOut = $action->execute(new MergeSalesEntitiesInput(
            entityKind: 'company',
            sourceId: $highUuid,
            targetId: $lowUuid,
            dryRun: true,
        ), $ctx);

        self::assertTrue($dryOut->dryRun);
        self::assertSame([$lowUuid, $highUuid], $dryOut->lockOrderUuids);
        self::assertNull($dryOut->redirectId);

        $execOut = $action->execute(new MergeSalesEntitiesInput(
            entityKind: 'company',
            sourceId: $highUuid,
            targetId: $lowUuid,
            dryRun: false,
            dryRunPlanDigest: $dryOut->dryRunPlanDigest,
        ), $ctx);

        self::assertFalse($execOut->dryRun);
        self::assertSame([$lowUuid, $highUuid], $finder->lockedOrder);
        self::assertNotNull($execOut->redirectId);
        self::assertSame(3, $execOut->survivingVersion);
        self::assertSame([EntityMergedEvent::CORE_EVENT_TYPE, EntityMergedEvent::SALES_EVENT_TYPE], $execOut->emittedEvents);
        self::assertNotNull($finder->recordedEvent);
        self::assertSame('core.entity.merged.v1', $finder->recordedEvent->eventType());

        // Verify PgDuplicateFinder emits ORDER BY id ASC FOR NO KEY UPDATE with ascending UUID bindings
        $capturedSql = '';
        $capturedBindings = [];
        $conn = $this->createStub(ConnectionInterface::class);
        $conn->method('select')->willReturnCallback(function (string $sql, array $bindings) use (&$capturedSql, &$capturedBindings, $lowUuid, $highUuid): array {
            $capturedSql = $sql;
            $capturedBindings = $bindings;

            return [
                (object) ['id' => $lowUuid, 'version' => 2],
                (object) ['id' => $highUuid, 'version' => 1],
            ];
        });

        $pgFinder = new PgDuplicateFinder($conn);
        $locked = $pgFinder->lockPairForMerge((string) $ctx->activeCompanyId?->value, 'company', $highUuid, $lowUuid);
        self::assertSame([$lowUuid, $highUuid], array_keys($locked));
        self::assertStringContainsString('ORDER BY id ASC', $capturedSql);
        self::assertStringContainsString('FOR NO KEY UPDATE', $capturedSql);
        self::assertSame([$ctx->activeCompanyId?->value, $lowUuid, $highUuid], $capturedBindings);
    }

    public function testMergeWithoutDryRunDigestFailsClosed(): void
    {
        $ctx = $this->makeContext();
        $action = new MergeSalesEntitiesAction(new DeduplicationMergeService(new SpyDuplicateFinder([])));

        try {
            $_res = $action->execute(new MergeSalesEntitiesInput(
                entityKind: 'contact',
                sourceId: UuidV7::generate(),
                targetId: UuidV7::generate(),
                dryRun: false,
                dryRunPlanDigest: null,
            ), $ctx);
            self::fail('Expected DomainProblem sales.merge_dry_run_required.');
        } catch (DomainProblem $problem) {
            self::assertSame('sales.merge_dry_run_required', $problem->errorCode);
            self::assertSame(422, $problem->httpStatus());
        }
    }

    private function makeContext(): OperationContext
    {
        $companyId = SdkUuidV7::fromString(UuidV7::generate());

        return new OperationContext(
            accountId: SdkUuidV7::fromString(UuidV7::generate()),
            activeCompanyId: $companyId,
            companyMode: 'scoped',
            visibleCompanyIds: [$companyId->value],
            actorUserId: SdkUuidV7::fromString(UuidV7::generate()),
            activeRoleId: SdkUuidV7::fromString(UuidV7::generate()),
            orgScopeLtree: 'root',
            licensedAppSlots: ['plan:base'],
            policyEpoch: 1,
            operationId: SdkUuidV7::fromString(UuidV7::generate()),
            idempotencyKey: 'merge-'.UuidV7::generate(),
            traceparent: '00-0123456789abcdef0123456789abcdef-0123456789abcdef-01',
            deadlineMonotonicNs: hrtime(true) + 5_000_000_000,
            channel: 'rest',
        );
    }
}

final class SpyDuplicateFinder implements DuplicateFinder
{
    /** @var list<string> */
    public array $lockedOrder = [];
    public ?DomainEvent $recordedEvent = null;

    /** @param array<string, array<string, mixed>> $records */
    public function __construct(private array $records) {}

    public function findDuplicates(string $companyId, string $entityKind, ?string $inn = null, ?string $email = null, ?string $phone = null, ?string $query = null, int $limit = 20): array
    {
        return array_values($this->records);
    }

    public function lockPairForMerge(string $companyId, string $entityKind, string $sourceId, string $targetId): array
    {
        $this->lockedOrder = DeduplicationMergeService::ascendingUuidOrder($sourceId, $targetId);
        $out = [];
        foreach ($this->lockedOrder as $id) {
            if (isset($this->records[$id])) {
                $out[$id] = $this->records[$id];
            }
        }

        return $out;
    }

    public function recordMergeRedirectAndArchiveSource(string $companyId, string $entityKind, string $sourceId, string $targetId, string $mergeOperationId, string $actorUserId, DomainEvent $event, OperationContext $ctx): array
    {
        $this->recordedEvent = $event;

        return [
            'redirect_id' => UuidV7::generate(),
            'surviving_version' => ((int) ($this->records[$targetId]['version'] ?? 1)) + 1,
        ];
    }
}
