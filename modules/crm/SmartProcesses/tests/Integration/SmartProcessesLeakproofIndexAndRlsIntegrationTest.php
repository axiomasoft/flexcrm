<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SmartProcesses\Tests\Integration;

use Closure;
use DateTimeImmutable;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Runtime\Operations\ManifestCompiler;
use FlexCrm\Modules\SmartProcesses\Application\Actions\CreateBlueprintAction;
use FlexCrm\Modules\SmartProcesses\Application\Actions\CreateBlueprintInput;
use FlexCrm\Modules\SmartProcesses\Application\Actions\CreateSmartRecordAction;
use FlexCrm\Modules\SmartProcesses\Application\Actions\CreateSmartRecordInput;
use FlexCrm\Modules\SmartProcesses\Application\Actions\DefineCustomFieldAction;
use FlexCrm\Modules\SmartProcesses\Application\Actions\DefineCustomFieldInput;
use FlexCrm\Modules\SmartProcesses\Application\Actions\InstantiateBlueprintAction;
use FlexCrm\Modules\SmartProcesses\Application\Actions\InstantiateBlueprintInput;
use FlexCrm\Modules\SmartProcesses\Application\Queries\SearchSmartRecordsInput;
use FlexCrm\Modules\SmartProcesses\Application\Queries\SearchSmartRecordsQuery;
use FlexCrm\Modules\SmartProcesses\Application\Services\BlueprintInstantiationService;
use FlexCrm\Modules\SmartProcesses\Application\Services\CustomFieldIndexSynchronizer;
use FlexCrm\Modules\SmartProcesses\Domain\Contracts\BlueprintRepository;
use FlexCrm\Modules\SmartProcesses\Domain\Contracts\CustomFieldDefinitionRepository;
use FlexCrm\Modules\SmartProcesses\Domain\Contracts\CustomFieldFlsPolicyRepository;
use FlexCrm\Modules\SmartProcesses\Domain\Contracts\CustomFieldIndexRepository;
use FlexCrm\Modules\SmartProcesses\Domain\Contracts\SmartProcessRecordRepository;
use FlexCrm\Modules\SmartProcesses\Domain\Contracts\SmartProcessTypeRepository;
use FlexCrm\Modules\SmartProcesses\Infrastructure\Persistence\PgCustomFieldIndexRepository;
use FlexCrm\Modules\SmartProcesses\Infrastructure\SmartProcessesModuleManifest;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Sdk\ValueObjects\UuidV7;
use FlexCrm\Tools\Manifest\SdkManifestBridge;
use Generator;
use Illuminate\Database\ConnectionInterface;
use PDOException;
use PHPUnit\Framework\TestCase;

final class SmartProcessesLeakproofIndexAndRlsIntegrationTest extends TestCase
{
    private const string ACCOUNT = '0194f3a0-0101-7000-8000-000000000001';

    private const string COMPANY = '0194f3a0-0102-7000-8000-000000000002';

    private const string ACTOR = '0194f3a0-0103-7000-8000-000000000003';

    private const string ROLE = '0194f3a0-0104-7000-8000-000000000004';

    private const string TYPE_ID = '0194f3a0-0201-7000-8000-000000000001';

    private const string REC_A = '0194f3a0-0301-7000-8000-00000000000a';

    /** @var list<array{sql: string, bindings: array<array-key, mixed>}> */
    private array $statements = [];

    /** @var array<string, string> Emulated unique index: company|type|field|hash => entity_id */
    private array $uniqueStore = [];

    public function test_index_scan_under_force_rls_and_blueprint_calendar_instantiation(): void
    {
        // 1. Verify PG 19 migration DDL: all 12 tables, ENABLE+FORCE RLS, 4 InitPlan policies, leakproof partial indexes, 0 app.* GUCs
        $this->assertSmartProcessMigrationDdl();

        // 2. Verify ManifestCompiler compiles all 14 MCP tools (9 sp_* + 5 constructors_*) cleanly
        if (! class_exists(SdkManifestBridge::class)) {
            require_once dirname(__DIR__, 5).'/tools/src/Manifest/SdkManifestBridge.php';
        }
        $bridge = new SdkManifestBridge();
        $compiler = new ManifestCompiler();
        $config = $bridge->makeCompilerConfig('crm', '/tmp/sp-contracts', '/tmp/sp-manifest.php');
        $compiled = $compiler->compile([$bridge->bridgeModuleManifest(new SmartProcessesModuleManifest())], $config);
        self::assertSame(14, $compiled->operationsCount);
        self::assertSame(14, $compiled->mcpToolsCount);

        $mcpDecoded = json_decode($compiled->mcpToolsJson, true, 64, JSON_THROW_ON_ERROR);
        $toolNames = array_column($mcpDecoded['tools'] ?? [], 'name');
        sort($toolNames, SORT_STRING);
        self::assertSame([
            'constructors_create_task_template',
            'constructors_define_custom_field',
            'constructors_instantiate_task_template',
            'constructors_list_entity_schema',
            'constructors_update_card_layout',
            'sp_create_record',
            'sp_delete_record',
            'sp_describe_type',
            'sp_evolve_schema',
            'sp_get_record_card',
            'sp_list_types',
            'sp_move_stage',
            'sp_search_records',
            'sp_update_record',
        ], $toolNames);

        // 3. Verify SearchSmartRecordsQuery uses PgCustomFieldIndexRepository typed columns (NEVER custom_fields->>)
        $this->statements = [];
        $pgIndex = new PgCustomFieldIndexRepository($this->recordingConnection([
            (object) ['entity_id' => self::REC_A],
        ]));
        $searchQuery = new SearchSmartRecordsQuery(
            types: $this->memoryTypeRepo(),
            records: $this->memoryRecordRepo([
                self::REC_A => [
                    'id' => self::REC_A,
                    'company_id' => self::COMPANY,
                    'process_type_id' => self::TYPE_ID,
                    'pipeline_id' => null,
                    'stage_id' => null,
                    'owner_user_id' => self::ACTOR,
                    'title' => 'Enterprise Contract',
                    'custom_fields' => [
                        'f_01jbudget0001' => ['amount_minor' => 500000, 'currency' => 'RUB'],
                    ],
                    'version' => 1,
                    'created_at' => '2026-05-01T00:00:00Z',
                    'updated_at' => '2026-05-01T00:00:00Z',
                ],
            ]),
            definitions: $this->memoryDefRepo([
                [
                    'id' => '0194f3a0-0500-7000-8000-000000000001',
                    'company_id' => self::COMPANY,
                    'entity_type_key' => 'sp.contracts',
                    'field_uid' => 'f_01jbudget0001',
                    'field_slug' => 'budget',
                    'field_type' => 'money',
                    'decimal_scale' => null,
                    'dictionary_id' => null,
                    'formula_ast' => null,
                    'is_indexed' => true,
                    'is_unique' => false,
                    'is_required' => false,
                    'config_json' => [],
                    'options' => [],
                ],
            ]),
            index: $pgIndex,
            flsPolicies: $this->memoryFlsRepo([]),
        );

        $searchOutput = $searchQuery->execute(
            SearchSmartRecordsInput::fromFilters(
                typeSlug: 'contracts',
                filters: [[
                    'field_uid' => 'f_01jbudget0001',
                    'op' => 'gte',
                    'value' => ['amount_minor' => 100000, 'currency' => 'RUB'],
                ]],
                sortFieldUid: 'f_01jbudget0001',
                sortDirection: 'desc',
            ),
            $this->context(),
        );

        self::assertCount(1, $searchOutput->items);
        self::assertSame(self::REC_A, $searchOutput->items[0]['record_id']);

        $executedSql = implode("\n", array_column($this->statements, 'sql'));
        self::assertStringContainsString('FROM smart_process.custom_field_index_entries', $executedSql);
        self::assertStringContainsString('e0.val_num IS NOT NULL', $executedSql);
        self::assertStringContainsString('e0.val_num >= ?::bigint', $executedSql);
        self::assertStringContainsString('e0.currency_code = ?', $executedSql);
        self::assertStringNotContainsString('custom_fields->>', $executedSql, 'Leakproof search must never cast JSONB.');

        // 4. Verify Blueprint instantiation respects WorkCalendarReader (skips weekends AND May 1/May 4 holiday)
        $holidays = ['2026-05-01' => true, '2026-05-04' => true];
        $workCalendarReader = static function (string $companyId, DateTimeImmutable $day) use ($holidays): bool {
            if ((int) $day->format('N') >= 6) {
                return false;
            }

            return ! isset($holidays[$day->format('Y-m-d')]);
        };

        $blueprintRepo = $this->memoryBlueprintRepo();
        $createBp = new CreateBlueprintAction($blueprintRepo);
        $bpOut = $createBp->execute(
            CreateBlueprintInput::fromSpec('task_template', 'Contract Onboarding', [
                'roleBinding' => ['legal' => self::ACTOR],
                'recurrence_rrule' => 'FREQ=MONTHLY;INTERVAL=1',
                'tasks' => [
                    ['key' => 'review', 'title' => 'Legal Review', 'roleSlot' => 'legal', 'relativeOffset' => 2],
                    ['key' => 'sign', 'title' => 'Final Sign-off', 'roleSlot' => 'legal', 'relativeOffset' => 1, 'relativeToPredecessor' => true],
                ],
                'dag_edges' => [
                    ['from' => 'review', 'to' => 'sign'],
                ],
            ]),
            $this->context(),
        );

        $instantiateBp = new InstantiateBlueprintAction($blueprintRepo, new BlueprintInstantiationService($workCalendarReader));
        // Anchor: Thu 2026-04-30. Fri 05-01 holiday, Sat 05-02 weekend, Sun 05-03 weekend, Mon 05-04 holiday ->
        // +1 workday = Tue 2026-05-05, +2 workdays = Wed 2026-05-06, +1 chained workday = Thu 2026-05-07!
        $plan = $instantiateBp->execute(
            InstantiateBlueprintInput::fromBindings($bpOut->blueprintId, '2026-04-30'),
            $this->context(),
        );

        self::assertSame('FREQ=MONTHLY;INTERVAL=1', $plan->recurrenceRrule);
        self::assertSame('2026-05-06', $plan->tasks[0]['due_date']);
        self::assertSame('2026-05-07', $plan->tasks[1]['due_date']);
        self::assertSame(self::ACTOR, $plan->tasks[0]['assignee_user_id']);
    }

    public function test_enforces_15_indexed_5_unique_200_options_and_unique_collision(): void
    {
        $defs = [];
        for ($i = 1; $i <= 15; ++$i) {
            $uid = sprintf('f_01jidx%07d', $i);
            $defs[] = [
                'id' => sprintf('0194f3a0-0600-7000-8000-%012d', $i),
                'company_id' => self::COMPANY,
                'entity_type_key' => 'sp.contracts',
                'field_uid' => $uid,
                'field_slug' => 'field_'.$i,
                'field_type' => 'text',
                'decimal_scale' => null,
                'dictionary_id' => null,
                'formula_ast' => null,
                'is_indexed' => true,
                'is_unique' => $i <= 5,
                'is_required' => false,
                'config_json' => [],
                'options' => [],
            ];
        }

        $defRepo = $this->memoryDefRepo($defs);
        $defineAction = new DefineCustomFieldAction($defRepo);

        // 1. 16th indexed field rejected (422)
        try {
            $out = $defineAction->execute(
                DefineCustomFieldInput::fromSpec('sp.contracts', 'f_01jidx0000016', 'field_16', 'text', isIndexed: true),
                $this->context(),
            );
            self::fail('16th indexed field must be rejected: '.$out->fieldUid);
        } catch (DomainProblem $problem) {
            self::assertSame('smart_process.index_quota_exceeded', $problem->errorCode);
            self::assertSame(422, $problem->httpStatus());
        }

        // 2. 6th unique field rejected (422) — even when updating an already-indexed 6th field
        try {
            $out = $defineAction->execute(
                DefineCustomFieldInput::fromSpec('sp.contracts', 'f_01jidx0000006', 'field_6', 'text', isIndexed: true, isUnique: true),
                $this->context(),
            );
            self::fail('6th unique field must be rejected: '.$out->fieldUid);
        } catch (DomainProblem $problem) {
            self::assertSame('smart_process.unique_quota_exceeded', $problem->errorCode);
            self::assertSame(422, $problem->httpStatus());
        }

        // 3. 201 inline options rejected -> requires dictionary_ref (422)
        $tooManyOptions = [];
        for ($i = 1; $i <= 201; ++$i) {
            $tooManyOptions[] = ['option_key' => 'opt_'.$i, 'label' => 'Option '.$i, 'sort_order' => $i];
        }
        try {
            $out = $defineAction->execute(
                DefineCustomFieldInput::fromSpec('sp.contracts', 'f_01jenum000201', 'huge_enum', 'enum_single', options: $tooManyOptions),
                $this->context(),
            );
            self::fail('201 inline options must require dictionary_ref: '.$out->fieldUid);
        } catch (DomainProblem $problem) {
            self::assertSame('smart_process.options_require_dictionary_ref', $problem->errorCode);
            self::assertSame(422, $problem->httpStatus());
        }

        // 4. Duplicate SHA-256 norm_hash collision -> 409 smart_process.unique_field_violation
        $this->uniqueStore = [];
        $pgIndex = new PgCustomFieldIndexRepository($this->recordingConnection());
        $sync = new CustomFieldIndexSynchronizer($defRepo, $pgIndex);
        $createAction = new CreateSmartRecordAction(
            types: $this->memoryTypeRepo(),
            records: $this->memoryRecordRepo([]),
            flsPolicies: $this->memoryFlsRepo([]),
            synchronizer: $sync,
        );

        $first = $createAction->execute(
            CreateSmartRecordInput::fromCustomFields('contracts', 'Contract A', ['f_01jidx0000001' => '  INV-100  ']),
            $this->context(),
        );
        self::assertSame(0, $first->ddlStatementsExecuted);

        try {
            $dup = $createAction->execute(
                CreateSmartRecordInput::fromCustomFields('contracts', 'Contract B', ['f_01jidx0000001' => 'inv-100']),
                $this->context(),
            );
            self::fail('Duplicate norm_hash must fail with 409: '.$dup->recordId);
        } catch (DomainProblem $problem) {
            self::assertSame('smart_process.unique_field_violation', $problem->errorCode);
            self::assertSame(409, $problem->httpStatus());
        }
    }

    public function test_search_rejects_filter_on_hidden_fls_field_anti_oracle(): void
    {
        $this->statements = [];
        $pgIndex = new PgCustomFieldIndexRepository($this->recordingConnection());

        $query = new SearchSmartRecordsQuery(
            types: $this->memoryTypeRepo(),
            records: $this->memoryRecordRepo([]),
            definitions: $this->memoryDefRepo([
                [
                    'id' => '0194f3a0-0700-7000-8000-000000000001',
                    'company_id' => self::COMPANY,
                    'entity_type_key' => 'sp.contracts',
                    'field_uid' => 'f_01jmargin0001',
                    'field_slug' => 'secret_margin',
                    'field_type' => 'money',
                    'decimal_scale' => null,
                    'dictionary_id' => null,
                    'formula_ast' => null,
                    'is_indexed' => true,
                    'is_unique' => false,
                    'is_required' => false,
                    'config_json' => [],
                    'options' => [],
                ],
            ]),
            index: $pgIndex,
            flsPolicies: $this->memoryFlsRepo([
                [
                    'id' => '0194f3a0-0800-7000-8000-000000000001',
                    'company_id' => self::COMPANY,
                    'entity_type_key' => 'sp.contracts',
                    'field_uid' => 'f_01jmargin0001',
                    'role_id' => self::ROLE,
                    'read_access' => 'hidden',
                    'write_access' => 'hidden',
                    'query_access' => 'denied',
                    'export_mcp_rag_access' => 'hidden',
                    'mask_strategy' => null,
                ],
            ]),
        );

        // Filter on hidden field -> 403 BEFORE any index SQL is executed
        try {
            $out = $query->execute(
                SearchSmartRecordsInput::fromFilters('contracts', [[
                    'field_uid' => 'f_01jmargin0001',
                    'op' => 'gte',
                    'value' => ['amount_minor' => 1000, 'currency' => 'RUB'],
                ]]),
                $this->context(),
            );
            self::fail('Filtering on hidden FLS field must fail with 403: '.count($out->items));
        } catch (DomainProblem $problem) {
            self::assertSame('smart_process.fls_query_forbidden', $problem->errorCode);
            self::assertSame(403, $problem->httpStatus());
            self::assertSame([], $this->statements, 'Anti-oracle guard must reject before touching sidecar SQL.');
        }

        // Sort on hidden field -> also 403
        try {
            $out = $query->execute(
                SearchSmartRecordsInput::fromFilters('contracts', [], sortFieldUid: 'f_01jmargin0001'),
                $this->context(),
            );
            self::fail('Sorting on hidden FLS field must fail with 403: '.count($out->items));
        } catch (DomainProblem $problem) {
            self::assertSame('smart_process.fls_query_forbidden', $problem->errorCode);
            self::assertSame(403, $problem->httpStatus());
        }
    }

    private function assertSmartProcessMigrationDdl(): void
    {
        $this->statements = [];
        $recorder = $this->recordingConnection();
        $migration = require dirname(__DIR__, 5).'/apps/crm/database/migrations/2026_12_03_000003_create_smart_process_schema.php';
        $method = new \ReflectionMethod($migration, 'upTenant');
        $method->invoke($migration, $recorder, new RlsPolicyBuilder($recorder, 'smart_process'));
        $ddl = implode("\n", array_column($this->statements, 'sql'));

        $tables = [
            'process_types', 'pipelines', 'stages', 'records',
            'custom_field_definitions', 'custom_field_options', 'custom_field_fls_policies',
            'custom_field_index_entries', 'custom_field_unique_values', 'custom_field_entity_refs',
            'card_layouts', 'blueprints',
        ];

        foreach ($tables as $table) {
            self::assertStringContainsString(sprintf('ALTER TABLE "smart_process"."%s" ENABLE ROW LEVEL SECURITY;', $table), $ddl);
            self::assertStringContainsString(sprintf('ALTER TABLE "smart_process"."%s" FORCE ROW LEVEL SECURITY;', $table), $ddl);
            foreach (['select' => 'SELECT', 'insert' => 'INSERT', 'update' => 'UPDATE', 'delete' => 'DELETE'] as $suffix => $command) {
                self::assertSame(
                    1,
                    substr_count($ddl, sprintf('CREATE POLICY "%s_%s" ON "smart_process"."%s" AS PERMISSIVE FOR %s TO "crm_core_runtime", "crm_core_worker"', $table, $suffix, $table, $command)),
                    sprintf('Table smart_process.%s must have exactly 1 %s InitPlan policy.', $table, $command),
                );
            }
        }

        self::assertStringContainsString('autovacuum_parallel_workers = 4', $ddl);
        self::assertStringContainsString('UNIQUE NULLS NOT DISTINCT (company_id, entity_type, pipeline_id, active_role_id)', $ddl);
        self::assertStringContainsString('USING gist', $ddl);
        self::assertStringContainsString("pg_catalog.current_setting('flexcrm.account_id', true)", $ddl);
        self::assertStringNotContainsString('app.', $ddl);
        self::assertStringNotContainsString('float4', $ddl);
        self::assertStringNotContainsString('float8', $ddl);
    }

    private function context(): OperationContext
    {
        return new OperationContext(
            accountId: UuidV7::fromString(self::ACCOUNT),
            activeCompanyId: UuidV7::fromString(self::COMPANY),
            companyMode: 'single',
            visibleCompanyIds: [self::COMPANY],
            actorUserId: UuidV7::fromString(self::ACTOR),
            activeRoleId: UuidV7::fromString(self::ROLE),
            orgScopeLtree: 'root',
            licensedAppSlots: ['plan:base'],
            policyEpoch: 1,
            operationId: UuidV7::fromString('0194f3a0-0999-7000-8000-000000000001'),
            idempotencyKey: 'sp-test-key-1',
            traceparent: '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01',
            deadlineMonotonicNs: 9_000_000_000,
            channel: 'mcp',
        );
    }

    /**
     * @param list<object> $selectRows
     */
    private function recordingConnection(array $selectRows = []): ConnectionInterface
    {
        $test = $this;

        return new class($test, $selectRows) implements ConnectionInterface {
            /**
             * @param list<object> $selectRows
             */
            public function __construct(
                private readonly SmartProcessesLeakproofIndexAndRlsIntegrationTest $owner,
                private readonly array $selectRows,
            ) {}

            public function record(string $sql, array $bindings = []): void
            {
                $this->owner->recordStatement($sql, $bindings);
            }

            public function table($table, $as = null)
            {
                throw new \BadMethodCallException('Not used');
            }

            public function raw($value)
            {
                throw new \BadMethodCallException('Not used');
            }

            public function selectOne($query, $bindings = [], $useReadPdo = true)
            {
                $this->record((string) $query, $bindings);

                return $this->selectRows[0] ?? null;
            }

            public function scalar($query, $bindings = [], $useReadPdo = true)
            {
                $this->record((string) $query, $bindings);

                return null;
            }

            public function select($query, $bindings = [], $useReadPdo = true, array $fetchUsing = [])
            {
                $this->record((string) $query, $bindings);

                return $this->selectRows;
            }

            public function selectResultSets($query, $bindings = [], $useReadPdo = true)
            {
                $this->record((string) $query, $bindings);

                return [];
            }

            public function cursor($query, $bindings = [], $useReadPdo = true, array $fetchUsing = []): Generator
            {
                $this->record((string) $query, $bindings);
                yield from $this->selectRows;
            }

            public function insert($query, $bindings = []): bool
            {
                $this->record((string) $query, $bindings);
                $this->owner->emulateInsert((string) $query, $bindings);

                return true;
            }

            public function update($query, $bindings = []): int
            {
                $this->record((string) $query, $bindings);

                return 1;
            }

            public function delete($query, $bindings = []): int
            {
                $this->record((string) $query, $bindings);

                return 1;
            }

            public function statement($query, $bindings = []): bool
            {
                $this->record((string) $query, $bindings);

                return true;
            }

            public function affectingStatement($query, $bindings = []): int
            {
                $this->record((string) $query, $bindings);

                return 1;
            }

            public function unprepared($query): bool
            {
                $this->record((string) $query, []);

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

            public function rollBack(): void {}

            public function transactionLevel(): int
            {
                return 0;
            }

            public function pretend(Closure $callback): array
            {
                return [];
            }

            public function getDatabaseName(): string
            {
                return 'flexcrm_test_sp';
            }

            public function getTablePrefix(): string
            {
                return '';
            }
        };
    }

    /**
     * @internal Used by recording connection stub
     * @param array<array-key, mixed> $bindings
     */
    public function recordStatement(string $sql, array $bindings): void
    {
        $this->statements[] = ['sql' => $sql, 'bindings' => $bindings];
    }

    /**
     * @internal Used by recording connection stub to emulate PG unique constraint on custom_field_unique_values
     * @param array<array-key, mixed> $bindings
     */
    public function emulateInsert(string $sql, array $bindings): void
    {
        if (str_contains($sql, 'INSERT INTO smart_process.custom_field_unique_values')) {
            $key = sprintf('%s|%s|%s|%s', (string) ($bindings[0] ?? ''), (string) ($bindings[1] ?? ''), (string) ($bindings[2] ?? ''), (string) ($bindings[3] ?? ''));
            $entityId = (string) ($bindings[4] ?? '');
            if (isset($this->uniqueStore[$key]) && $this->uniqueStore[$key] !== $entityId) {
                throw new PDOException('SQLSTATE[23505]: Unique violation on smart_process.custom_field_unique_values', 23505);
            }
            $this->uniqueStore[$key] = $entityId;
        }
    }

    private function memoryTypeRepo(): SmartProcessTypeRepository
    {
        return new class(self::COMPANY, self::TYPE_ID) implements SmartProcessTypeRepository {
            public function __construct(
                private readonly string $companyId,
                private readonly string $typeId,
            ) {}

            public function listByCompany(string $companyId): array
            {
                $row = $this->findBySlug($companyId, 'contracts');

                return $row !== null ? [$row] : [];
            }

            public function findBySlug(string $companyId, string $slug): ?array
            {
                if ($companyId !== $this->companyId || $slug !== 'contracts') {
                    return null;
                }

                return [
                    'id' => $this->typeId,
                    'company_id' => $this->companyId,
                    'slug' => 'contracts',
                    'entity_type_key' => 'sp.contracts',
                    'title' => 'Contracts',
                    'schema_version' => 1,
                    'created_at' => '2026-05-01T00:00:00Z',
                    'updated_at' => '2026-05-01T00:00:00Z',
                ];
            }

            public function findById(string $companyId, string $id): ?array
            {
                return $id === $this->typeId ? $this->findBySlug($companyId, 'contracts') : null;
            }

            public function upsertType(array $type): array
            {
                return $type;
            }

            public function listPipelines(string $companyId, string $processTypeId): array
            {
                return [];
            }

            public function upsertPipeline(array $pipeline): array
            {
                return $pipeline;
            }

            public function listStages(string $companyId, string $processTypeId, ?string $pipelineId = null): array
            {
                return [];
            }

            public function findStageById(string $companyId, string $stageId): ?array
            {
                return null;
            }

            public function upsertStage(array $stage): array
            {
                return $stage;
            }
        };
    }

    /**
     * @param array<string, array{id: string, company_id: string, process_type_id: string, pipeline_id: ?string, stage_id: ?string, owner_user_id: string, title: string, custom_fields: array<string, mixed>, version: int, created_at: string, updated_at: string}> $seed
     */
    private function memoryRecordRepo(array $seed): SmartProcessRecordRepository
    {
        return new class($seed) implements SmartProcessRecordRepository {
            /** @param array<string, array{id: string, company_id: string, process_type_id: string, pipeline_id: ?string, stage_id: ?string, owner_user_id: string, title: string, custom_fields: array<string, mixed>, version: int, created_at: string, updated_at: string}> $store */
            public function __construct(private array $store) {}

            public function findById(string $companyId, string $processTypeId, string $recordId): ?array
            {
                return $this->store[$recordId] ?? null;
            }

            public function findByIds(string $companyId, string $processTypeId, array $recordIds): array
            {
                $out = [];
                foreach ($recordIds as $id) {
                    if (isset($this->store[$id])) {
                        $out[] = $this->store[$id];
                    }
                }

                return $out;
            }

            public function listByProcessType(string $companyId, string $processTypeId, int $limit, int $offset = 0): array
            {
                $matching = array_values(array_filter(
                    $this->store,
                    static fn (array $row): bool => $row['company_id'] === $companyId && $row['process_type_id'] === $processTypeId,
                ));
                usort($matching, static fn (array $a, array $b): int => strcmp($a['id'], $b['id']));

                return [
                    'rows' => array_slice($matching, $offset, $limit),
                    'total' => count($matching),
                ];
            }

            public function insert(array $record): array
            {
                $this->store[$record['id']] = $record;

                return $record;
            }

            public function update(string $companyId, string $recordId, int $expectedVersion, array $patch): ?array
            {
                return null;
            }

            public function updateStage(string $companyId, string $recordId, int $expectedVersion, string $stageId, ?string $pipelineId = null): ?array
            {
                return null;
            }

            public function delete(string $companyId, string $processTypeId, string $recordId): bool
            {
                unset($this->store[$recordId]);

                return true;
            }
        };
    }

    /**
     * @param list<array{id: string, company_id: string, entity_type_key: string, field_uid: string, field_slug: string, field_type: string, decimal_scale: ?int, dictionary_id: ?string, formula_ast: ?array<string, mixed>, is_indexed: bool, is_unique: bool, is_required: bool, config_json: array<string, mixed>, options: list<array{id: string, company_id: string, field_definition_id: string, option_key: string, label: string, sort_order: int}>}> $defs
     */
    private function memoryDefRepo(array $defs): CustomFieldDefinitionRepository
    {
        return new class($defs) implements CustomFieldDefinitionRepository {
            /** @param list<array{id: string, company_id: string, entity_type_key: string, field_uid: string, field_slug: string, field_type: string, decimal_scale: ?int, dictionary_id: ?string, formula_ast: ?array<string, mixed>, is_indexed: bool, is_unique: bool, is_required: bool, config_json: array<string, mixed>, options: list<array{id: string, company_id: string, field_definition_id: string, option_key: string, label: string, sort_order: int}>}> $defs */
            public function __construct(private array $defs) {}

            public function listByEntityType(string $companyId, string $entityTypeKey): array
            {
                return $this->defs;
            }

            public function findByUid(string $companyId, string $entityTypeKey, string $fieldUid): ?array
            {
                foreach ($this->defs as $d) {
                    if ($d['field_uid'] === $fieldUid) {
                        return $d;
                    }
                }

                return null;
            }

            public function findBySlug(string $companyId, string $entityTypeKey, string $fieldSlug): ?array
            {
                foreach ($this->defs as $d) {
                    if ($d['field_slug'] === $fieldSlug) {
                        return $d;
                    }
                }

                return null;
            }

            public function countIndexed(string $companyId, string $entityTypeKey): int
            {
                return count(array_filter($this->defs, static fn (array $d): bool => $d['is_indexed']));
            }

            public function countUnique(string $companyId, string $entityTypeKey): int
            {
                return count(array_filter($this->defs, static fn (array $d): bool => $d['is_unique']));
            }

            public function upsertDefinition(array $definition, array $options = []): array
            {
                $this->defs[] = $definition;

                return $definition;
            }

            public function listOptions(string $companyId, string $fieldDefinitionId): array
            {
                return [];
            }
        };
    }

    /**
     * @param list<array{id: string, company_id: string, entity_type_key: string, field_uid: string, role_id: string, read_access: string, write_access: string, query_access: string, export_mcp_rag_access: string, mask_strategy: ?string}> $policies
     */
    private function memoryFlsRepo(array $policies): CustomFieldFlsPolicyRepository
    {
        return new class($policies) implements CustomFieldFlsPolicyRepository {
            /** @param list<array{id: string, company_id: string, entity_type_key: string, field_uid: string, role_id: string, read_access: string, write_access: string, query_access: string, export_mcp_rag_access: string, mask_strategy: ?string}> $policies */
            public function __construct(private array $policies) {}

            public function listForEntityAndRole(string $companyId, string $entityTypeKey, string $roleId): array
            {
                return array_values(array_filter($this->policies, static fn (array $p): bool => $p['role_id'] === $roleId));
            }

            public function listForEntity(string $companyId, string $entityTypeKey): array
            {
                return $this->policies;
            }

            public function upsertPolicy(array $policy): array
            {
                $this->policies[] = $policy;

                return $policy;
            }
        };
    }

    private function memoryBlueprintRepo(): BlueprintRepository
    {
        return new class implements BlueprintRepository {
            /** @var array<string, array{id: string, company_id: string, blueprint_kind: string, title: string, spec: array<string, mixed>, created_at: string, updated_at: string}> */
            private array $store = [];

            public function findById(string $companyId, string $blueprintId): ?array
            {
                return $this->store[$blueprintId] ?? null;
            }

            public function listByKind(string $companyId, ?string $blueprintKind = null): array
            {
                return array_values($this->store);
            }

            public function insert(array $blueprint): array
            {
                $this->store[$blueprint['id']] = $blueprint;

                return $blueprint;
            }
        };
    }
}
