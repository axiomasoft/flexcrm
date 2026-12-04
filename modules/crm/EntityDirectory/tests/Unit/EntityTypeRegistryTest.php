<?php

declare(strict_types=1);

namespace FlexCrm\Modules\EntityDirectory\Tests\Unit;

use Closure;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\EntityDirectory\Application\Actions\RegisterRuntimeEntityTypeAction;
use FlexCrm\Modules\EntityDirectory\Application\Actions\RegisterRuntimeEntityTypeInput;
use FlexCrm\Modules\EntityDirectory\Domain\Contracts\IdempotencyKeyStore;
use FlexCrm\Modules\EntityDirectory\Domain\Entities\RegisteredEntityType;
use FlexCrm\Modules\EntityDirectory\Domain\Services\EntityTypeRegistry;
use FlexCrm\Modules\EntityDirectory\Infrastructure\Persistence\PgEntityTypeCatalogRepository;
use FlexCrm\Sdk\Entity\DiscussionProfile;
use FlexCrm\Sdk\Entity\DriveProfile;
use FlexCrm\Sdk\Entity\EntityTypeContributor;
use FlexCrm\Sdk\Entity\EntityTypeDescriptor;
use FlexCrm\Sdk\Entity\EntityTypeKey;
use FlexCrm\Sdk\Entity\RetentionProfile;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Sdk\ValueObjects\UuidV7;
use Generator;
use Illuminate\Database\ConnectionInterface;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class EntityTypeRegistryTest extends TestCase
{
    private const string ACCOUNT = '0194f3a0-0101-7000-8000-000000000001';

    private const string COMPANY = '0194f3a0-0102-7000-8000-000000000002';

    private const string OTHER_COMPANY = '0194f3a0-0109-7000-8000-000000000009';

    private const string ACTOR = '0194f3a0-0103-7000-8000-000000000003';

    private const string ROLE = '0194f3a0-0104-7000-8000-000000000004';

    /** @var array<string, object> */
    private array $catalogRows = [];

    /** @var list<string> */
    private array $statements = [];

    public function test_merges_aot_and_runtime_sp_types(): void
    {
        $catalog = new PgEntityTypeCatalogRepository($this->catalogConnection());
        $registry = new EntityTypeRegistry([self::coreContributor(), self::verticalContributor()], $catalog);
        $action = new RegisterRuntimeEntityTypeAction($registry, $catalog, self::unusedIdempotency());

        $output = $action->execute(new RegisterRuntimeEntityTypeInput('contract', 'Contract', 'Contracts'), $this->context());

        self::assertSame('sp.contract', $output->typeKey);
        self::assertSame(RegisteredEntityType::SOURCE_RUNTIME_SP, $output->sourceKind);
        self::assertSame('sp.contract', $output->capabilityPrefix);
        self::assertSame(1, $output->schemaVersion);
        self::assertSame(0, $output->ddlStatementsExecuted);

        // Zero DDL: registering a runtime type is a single catalog INSERT.
        foreach ($this->statements as $sql) {
            self::assertDoesNotMatchRegularExpression('/\b(?:CREATE|ALTER|DROP|TRUNCATE|GRANT|REVOKE|COMMENT)\b/i', $sql);
        }
        $inserts = array_filter($this->statements, static fn (string $sql): bool => str_contains($sql, 'INSERT INTO entities.entity_type_catalog'));
        self::assertCount(1, $inserts);

        $types = $registry->typesFor(self::COMPANY);
        self::assertSame(
            ['projects.project', 'sales.deal', 'sp.contract', 'tasks.task', 'vert_construction.object'],
            array_keys($types),
        );
        self::assertSame(RegisteredEntityType::SOURCE_AOT_CORE, $types['sales.deal']->sourceKind);
        self::assertSame(RegisteredEntityType::SOURCE_AOT_VERTICAL, $types['vert_construction.object']->sourceKind);
        self::assertSame('app:construction', $types['vert_construction.object']->requiredAppSlot);
        self::assertSame(RegisteredEntityType::SOURCE_RUNTIME_SP, $types['sp.contract']->sourceKind);
        self::assertSame(self::COMPANY, $types['sp.contract']->companyId);
        self::assertSame('Contracts', $types['sp.contract']->displayNamePlural);

        // Runtime rows stay inside their company; AOT types are visible everywhere.
        self::assertNotNull($registry->find('sp.contract', self::COMPANY));
        self::assertNull($registry->find('sp.contract', self::OTHER_COMPANY));
        self::assertNotNull($registry->find('tasks.task', self::OTHER_COMPANY));
        self::assertArrayNotHasKey('sp.contract', $registry->typesFor(self::OTHER_COMPANY));
        self::assertNull($registry->find('unknown.thing', self::COMPANY));
    }

    public function test_rejects_duplicate_and_invalid_keys(): void
    {
        $catalog = new PgEntityTypeCatalogRepository($this->catalogConnection());

        // Duplicate AOT contributions.
        $duplicate = new EntityTypeRegistry([self::coreContributor(), self::coreContributor()], $catalog);
        self::assertProblem('entities.duplicate_entity_type', static fn (): array => $duplicate->aotTypes());

        // AOT contributors may not squat the reserved runtime `sp` domain.
        $squatter = new class implements EntityTypeContributor {
            public function entityTypes(): array
            {
                return [new EntityTypeDescriptor(EntityTypeKey::fromString('sp.contract'), 'crm', 'smart_process.records', 'Contract', new DiscussionProfile(true), new DriveProfile(false), new RetentionProfile())];
            }
        };
        self::assertProblem('entities.invalid_entity_type', static fn (): array => (new EntityTypeRegistry([$squatter], $catalog))->aotTypes());

        $registry = new EntityTypeRegistry([self::coreContributor()], $catalog);
        $action = new RegisterRuntimeEntityTypeAction($registry, $catalog, self::unusedIdempotency());

        // Invalid runtime keys (EntityTypeKey + sp.<slug> regex).
        foreach (['Bad-Slug', 'x', 'contract.v2', str_repeat('a', 41)] as $slug) {
            self::assertProblem('entities.invalid_entity_type', fn (): mixed => $action->execute(new RegisterRuntimeEntityTypeInput($slug, 'T', 'Ts'), $this->context()));
        }

        // Duplicate runtime registration -> 409 without a second INSERT.
        $first = $action->execute(new RegisterRuntimeEntityTypeInput('invoice_draft', 'Invoice draft', 'Invoice drafts'), $this->context());
        self::assertSame('sp.invoice_draft', $first->typeKey);
        $before = count($this->statements);
        try {
            $duplicate = $action->execute(new RegisterRuntimeEntityTypeInput('invoice_draft', 'Invoice draft', 'Invoice drafts'), $this->context());
            self::fail('A duplicate runtime type must be rejected: '.$duplicate->typeKey);
        } catch (DomainProblem $problem) {
            self::assertSame('entities.duplicate_entity_type', $problem->errorCode);
            self::assertSame(409, $problem->httpStatus());
        }
        $after = array_slice($this->statements, $before);
        self::assertSame([], array_values(array_filter($after, static fn (string $sql): bool => str_contains($sql, 'INSERT'))));

        // A paid seat requires a tariff slot.
        self::assertProblem('entities.invalid_entity_type', fn (): mixed => $action->execute(
            new RegisterRuntimeEntityTypeInput('seat_only', 'Seat', 'Seats', tariffSlot: null, requiresAppSeat: true),
            $this->context(),
        ));
    }

    private static function assertProblem(string $code, Closure $work): void
    {
        try {
            $work();
        } catch (DomainProblem $problem) {
            self::assertSame($code, $problem->errorCode);

            return;
        }
        self::fail(sprintf('Expected DomainProblem "%s".', $code));
    }

    private static function coreContributor(): EntityTypeContributor
    {
        return new class implements EntityTypeContributor {
            public function entityTypes(): array
            {
                $make = static fn (string $key, string $table, string $name): EntityTypeDescriptor => new EntityTypeDescriptor(
                    EntityTypeKey::fromString($key),
                    'crm',
                    $table,
                    $name,
                    new DiscussionProfile(true),
                    new DriveProfile(true),
                    new RetentionProfile(),
                );

                return [
                    $make('sales.deal', 'sales.deals', 'Deal'),
                    $make('tasks.task', 'tasks.tasks', 'Task'),
                    $make('projects.project', 'projects.projects', 'Project'),
                ];
            }
        };
    }

    private static function verticalContributor(): EntityTypeContributor
    {
        return new class implements EntityTypeContributor {
            public function entityTypes(): array
            {
                return [new EntityTypeDescriptor(
                    EntityTypeKey::fromString('vert_construction.object'),
                    'crm',
                    'vert_construction.objects',
                    'Construction object',
                    new DiscussionProfile(true),
                    new DriveProfile(true),
                    new RetentionProfile(),
                    requiredAppSlot: 'app:construction',
                )];
            }
        };
    }

    private static function unusedIdempotency(): IdempotencyKeyStore
    {
        return new class implements IdempotencyKeyStore {
            public function claim(string $accountScope, string $idempotencyKey, string $requestJcsSha256Hex, int $ttlSeconds = self::DEFAULT_TTL_SECONDS): array
            {
                throw new RuntimeException('Idempotency is not exercised without a key.');
            }

            public function complete(string $accountScope, string $idempotencyKey, int $statusCode, array $responsePayload): void
            {
                throw new RuntimeException('Idempotency is not exercised without a key.');
            }
        };
    }

    private function context(): OperationContext
    {
        return new OperationContext(
            accountId: UuidV7::fromString(self::ACCOUNT),
            activeCompanyId: UuidV7::fromString(self::COMPANY),
            companyMode: 'scoped',
            visibleCompanyIds: [self::COMPANY],
            actorUserId: UuidV7::fromString(self::ACTOR),
            activeRoleId: UuidV7::fromString(self::ROLE),
            orgScopeLtree: null,
            licensedAppSlots: ['plan:base'],
            policyEpoch: 1,
            operationId: UuidV7::fromString('0194f3a0-0105-7000-8000-000000000005'),
            idempotencyKey: null,
            traceparent: '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01',
            deadlineMonotonicNs: PHP_INT_MAX,
            channel: 'rest',
        );
    }

    /**
     * Records every SQL statement and emulates `entities.entity_type_catalog` (RLS company filter included).
     */
    private function catalogConnection(): ConnectionInterface
    {
        $rows = &$this->catalogRows;
        $log = &$this->statements;
        $handler = static function (string $sql, array $bindings) use (&$rows): mixed {
            if (str_contains($sql, 'INSERT INTO entities.entity_type_catalog')) {
                [$key, $kind, $prefix, $company, $active, $version, $cell, $module, $singular, $plural, $slot, $seat, $caps, $actor] = $bindings;
                if (isset($rows[$key])) {
                    return null;
                }
                $rows[$key] = (object) [
                    'type_key' => $key, 'source_kind' => $kind, 'capability_prefix' => $prefix, 'company_id' => $company,
                    'is_active' => $active, 'schema_version' => $version, 'owner_cell' => $cell, 'owner_module' => $module,
                    'title_singular' => $singular, 'title_plural' => $plural, 'tariff_slot' => $slot,
                    'requires_app_seat' => $seat, 'capabilities_json' => $caps, 'created_by_actor_id' => $actor,
                ];

                return $rows[$key];
            }
            if (str_contains($sql, 'WHERE c.type_key = ?')) {
                return $rows[$bindings[0]] ?? null;
            }
            if (str_contains($sql, 'WHERE c.is_active = true')) {
                $company = $bindings[0];
                $visible = array_filter($rows, static fn (object $row): bool => $row->is_active === true && ($row->company_id === null || $row->company_id === $company));
                ksort($visible);

                return array_values($visible);
            }

            throw new RuntimeException('Unexpected SQL: '.$sql);
        };

        return new class($handler, $log) implements ConnectionInterface {
            /** @var list<string> */
            private array $log;

            /**
             * @param list<string> $log
             */
            public function __construct(private readonly Closure $handler, array &$log)
            {
                $this->log = &$log;
            }

            public function getDatabaseName(): string
            {
                return 'acc_0123456789abcdef0123456789abcdef';
            }

            public function table($table, $as = null)
            {
                throw new RuntimeException('Query builder unused.');
            }

            public function raw($value)
            {
                return $value;
            }

            public function selectOne($query, $bindings = [], $useReadPdo = true): mixed
            {
                $this->log[] = (string) $query;

                return ($this->handler)((string) $query, $bindings);
            }

            public function scalar($query, $bindings = [], $useReadPdo = true): mixed
            {
                return null;
            }

            public function select($query, $bindings = [], $useReadPdo = true, array $fetchUsing = []): array
            {
                $this->log[] = (string) $query;
                $rows = ($this->handler)((string) $query, $bindings);

                return is_array($rows) ? $rows : [];
            }

            public function cursor($query, $bindings = [], $useReadPdo = true, array $fetchUsing = []): Generator
            {
                yield from $this->select($query, $bindings, $useReadPdo);
            }

            public function insert($query, $bindings = []): bool
            {
                $this->log[] = (string) $query;

                return true;
            }

            public function update($query, $bindings = []): int
            {
                $this->log[] = (string) $query;

                return 1;
            }

            public function delete($query, $bindings = []): int
            {
                $this->log[] = (string) $query;

                return 1;
            }

            public function statement($query, $bindings = []): bool
            {
                $this->log[] = (string) $query;

                return true;
            }

            public function affectingStatement($query, $bindings = []): int
            {
                $this->log[] = (string) $query;

                return 1;
            }

            public function unprepared($query): bool
            {
                $this->log[] = (string) $query;

                return true;
            }

            public function prepareBindings(array $bindings): array
            {
                return $bindings;
            }

            public function transaction(Closure $callback, $attempts = 1): mixed
            {
                return $callback($this);
            }

            public function beginTransaction(): void {}

            public function commit(): void {}

            public function rollBack($toLevel = null): void {}

            public function transactionLevel(): int
            {
                return 1;
            }

            public function pretend(Closure $callback): array
            {
                return [];
            }
        };
    }
}
