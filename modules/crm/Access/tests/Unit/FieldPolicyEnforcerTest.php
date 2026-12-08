<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Tests\Unit;

use Closure;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Scope\SchemaSearchPath;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Runtime\Operations\CompiledOperationSpec;
use FlexChassis\Runtime\Operations\OperationChannel;
use FlexChassis\Runtime\Operations\OperationPipeline;
use FlexChassis\Runtime\Operations\OperationRequestEnvelope;
use FlexChassis\Runtime\Operations\OperationResultEnvelope;
use FlexChassis\Runtime\Operations\PipelineHooks;
use FlexCrm\Modules\Access\Application\Services\FieldPolicyEnforcer;
use FlexCrm\Modules\Access\Contracts\FieldPolicyMode;
use FlexCrm\Modules\Access\Domain\ValueObjects\FlsMaskingEngine;
use FlexCrm\Modules\Access\Infrastructure\Runtime\AccessControlFieldProjectionHook;
use FlexCrm\Sdk\Entity\EntityRef;
use FlexCrm\Sdk\Entity\EntitySummaryItem;
use FlexCrm\Sdk\Entity\EntityTypeKey;
use FlexCrm\Sdk\ValueObjects\UuidV7;
use Illuminate\Database\ConnectionInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Unit tests for 4-contour FLS enforcement (`FieldPolicyEnforcer` + `FlsMaskingEngine` + `AccessControlFieldProjectionHook`).
 */
final class FieldPolicyEnforcerTest extends TestCase
{
    private FieldPolicyEnforcer $enforcer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->enforcer = new FieldPolicyEnforcer();
    }

    public function testPositiveReadOnlyReadWriteMaskedFormattingAndCreateWithHiddenServerDefault(): void
    {
        $policy = [
            'id' => FieldPolicyMode::ReadOnly,
            'title' => FieldPolicyMode::ReadWrite,
            'code' => FieldPolicyMode::ReadOnly,
            'inn' => ['mode' => FieldPolicyMode::Masked, 'mask_pattern' => FlsMaskingEngine::PATTERN_INN],
            'phone' => ['mode' => FieldPolicyMode::Masked, 'mask_pattern' => FlsMaskingEngine::PATTERN_PHONE],
            'passport' => ['mode' => FieldPolicyMode::Masked, 'mask_pattern' => FlsMaskingEngine::PATTERN_PASSPORT],
            'margin' => ['mode' => FieldPolicyMode::Masked, 'mask_pattern' => FlsMaskingEngine::PATTERN_MARGIN],
            'email' => ['mode' => FieldPolicyMode::Masked, 'mask_pattern' => FlsMaskingEngine::PATTERN_EMAIL_DOMAIN],
            'secret_cost' => FieldPolicyMode::Hidden,
        ];

        $record = [
            'id' => '0194f3a0-0030-7000-8000-000000000001',
            'title' => 'Enterprise Contract',
            'code' => 'DEAL-2026-001',
            'inn' => '7707089012',
            'phone' => '+7 (999) 123-45-67',
            'passport' => '4510 125678',
            'margin' => '42.50',
            'email' => 'cfo@example.ru',
            'secret_cost' => '150000.00',
        ];

        $sanitized = $this->enforcer->sanitizeRecord('sales.deal', $record, $policy, isExportContext: false);

        self::assertSame('Enterprise Contract', $sanitized['title']);
        self::assertSame('DEAL-2026-001', $sanitized['code']);
        self::assertSame('77****9012', $sanitized['inn']);
        self::assertSame('+7 (***) ***-45-67', $sanitized['phone']);
        self::assertSame('**** **5678', $sanitized['passport']);
        self::assertSame('***', $sanitized['margin']);
        self::assertSame('***@example.ru', $sanitized['email']);
        self::assertArrayNotHasKey('secret_cost', $sanitized);

        $meta = $sanitized['meta'] ?? null;
        self::assertIsArray($meta);
        self::assertSame(['secret_cost'], $meta['redacted_fields'] ?? null);
        $fieldMeta = $meta['field_metadata'] ?? null;
        self::assertIsArray($fieldMeta);
        self::assertIsArray($fieldMeta['title'] ?? null);
        self::assertIsArray($fieldMeta['code'] ?? null);
        self::assertIsArray($fieldMeta['inn'] ?? null);
        self::assertTrue($fieldMeta['title']['editable'] ?? false);
        self::assertFalse($fieldMeta['code']['editable'] ?? true);
        self::assertFalse($fieldMeta['inn']['editable'] ?? true);

        // CREATE without sending the Hidden field (which has a server-side default) passes cleanly.
        $this->enforcer->assertWritableOrFail('sales.deal', ['title'], $policy);
    }

    public function testPositiveBuildSelectProjectionForNativeAndSmartProcessJsonb(): void
    {
        $policy = [
            'id' => FieldPolicyMode::ReadOnly,
            'title' => FieldPolicyMode::ReadWrite,
            'amount' => FieldPolicyMode::ReadOnly,
            'inn' => ['mode' => FieldPolicyMode::Masked, 'mask_pattern' => 'inn'],
            'margin' => FieldPolicyMode::Hidden,
            'custom_fields.secret_rate' => FieldPolicyMode::Hidden,
            'custom_fields.public_note' => FieldPolicyMode::ReadWrite,
        ];

        $projection = $this->enforcer->buildSelectProjection(
            entityType: 'sp.claims',
            requestedColumns: ['id', 'title', 'amount', 'inn', 'margin', 'custom_fields'],
            policy: $policy,
            requestedAggregates: [
                'sum_amount' => ['fn' => 'SUM', 'field' => 'amount'],
                'avg_amount' => ['fn' => 'AVG', 'field' => 'amount'],
                'sum_margin' => ['fn' => 'SUM', 'field' => 'margin'],
                'avg_inn' => ['fn' => 'AVG', 'field' => 'inn'],
                'min_margin' => ['fn' => 'MIN', 'field' => 'margin'],
                'max_inn' => ['fn' => 'MAX', 'field' => 'inn'],
            ],
            isSmartProcess: true,
        );

        self::assertNotContains('margin', $projection['columns']);
        self::assertContains('id', $projection['columns']);
        self::assertContains('title', $projection['columns']);
        self::assertContains('inn', $projection['columns']);
        self::assertSame(['margin'], $projection['excluded_hidden_columns']);
        self::assertSame(['inn'], $projection['masked_columns']);
        self::assertSame('custom_fields - ?::text[]', $projection['custom_fields_sql']);
        self::assertContains('custom_fields - ?::text[] AS "custom_fields"', $projection['select_expressions']);
        self::assertSame(['margin', 'secret_rate'], $projection['hidden_custom_field_keys']);
        self::assertSame(['{margin,secret_rate}'], $projection['bindings']);

        self::assertSame('SUM("amount") AS "sum_amount"', $projection['aggregates']['sum_amount']);
        self::assertSame('AVG("amount") AS "avg_amount"', $projection['aggregates']['avg_amount']);
        self::assertNull($projection['aggregates']['sum_margin'], 'SUM on Hidden must be null.');
        self::assertNull($projection['aggregates']['avg_inn'], 'AVG on Masked must be null.');
        self::assertNull($projection['aggregates']['min_margin'], 'MIN on Hidden must be null.');
        self::assertNull($projection['aggregates']['max_inn'], 'MAX on Masked must be null.');
    }

    public function testNegativeReadHiddenCompletelyUnsetRecursivelyInUiExportAndRag(): void
    {
        $policy = [
            'id' => FieldPolicyMode::ReadOnly,
            'title' => FieldPolicyMode::ReadWrite,
            'subtitle' => FieldPolicyMode::Hidden,
            'status_badge' => ['mode' => FieldPolicyMode::Masked, 'mask_pattern' => 'full'],
            'inn' => ['mode' => FieldPolicyMode::Masked, 'mask_pattern' => 'inn'],
            'margin' => FieldPolicyMode::Hidden,
            'custom_fields.secret_note' => FieldPolicyMode::Hidden,
            'custom_fields.public_tag' => FieldPolicyMode::ReadOnly,
        ];

        $summaryItem = new EntitySummaryItem(
            ref: new EntityRef(
                EntityTypeKey::fromString('sales.deal'),
                UuidV7::fromString('0194f3a0-0030-7000-8000-000000000009'),
            ),
            title: 'Deal Summary',
            subtitle: 'Confidential Margin 42%',
            statusBadge: 'VIP',
            updatedAtIso: '2026-12-03T12:00:00Z',
            aclVersion: 1,
            redactedBadge: false,
        );

        $record = [
            'id' => '0194f3a0-0030-7000-8000-000000000009',
            'title' => 'Alpha Deal',
            'inn' => '7707089012',
            'margin' => '42.50',
            'custom_fields' => [
                'secret_note' => 'do-not-leak',
                'public_tag' => 'enterprise',
            ],
            'summary' => [
                'title' => 'Alpha Deal',
                'inn' => '7707089012',
                'margin' => '42.50',
            ],
            'items' => [
                ['id' => 'line-1', 'title' => 'Item 1', 'inn' => '7707089012', 'margin' => '15.00'],
            ],
            'entity_summary' => $summaryItem,
        ];

        // 1. UI projection: Hidden keys completely absent (never null!), recursive strip, redacted_fields names only
        $ui = $this->enforcer->sanitizeRecord('sales.deal', $record, $policy, isExportContext: false, isRagContext: false);
        self::assertArrayNotHasKey('margin', $ui);
        self::assertIsArray($ui['custom_fields'] ?? null);
        self::assertArrayNotHasKey('secret_note', $ui['custom_fields']);
        self::assertSame('enterprise', $ui['custom_fields']['public_tag']);
        self::assertIsArray($ui['summary'] ?? null);
        self::assertArrayNotHasKey('margin', $ui['summary']);
        self::assertSame('77****9012', $ui['summary']['inn']);
        self::assertIsArray($ui['items'] ?? null);
        self::assertIsArray($ui['items'][0] ?? null);
        self::assertArrayNotHasKey('margin', $ui['items'][0]);
        self::assertInstanceOf(EntitySummaryItem::class, $ui['entity_summary'] ?? null);
        self::assertNull($ui['entity_summary']->subtitle);
        self::assertSame('***', $ui['entity_summary']->statusBadge);

        $encodedUi = json_encode($ui, JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('42.50', $encodedUi);
        self::assertStringNotContainsString('do-not-leak', $encodedUi);
        self::assertStringNotContainsString('7707089012', $encodedUi);

        // 2. Aggregates on Hidden/Masked are strictly null
        $aggs = $this->enforcer->sanitizeAggregates([
            'sum_margin' => ['field' => 'margin', 'value' => 12345],
            'avg_inn' => ['field' => 'inn', 'value' => 7707],
            'count_title' => ['field' => 'title', 'value' => 10],
        ], $policy);
        self::assertNull($aggs['sum_margin']);
        self::assertNull($aggs['avg_inn']);
        self::assertSame(10, $aggs['count_title']);

        // 3. Export projection: Hidden key absent, NO meta block, Hidden absent from CSV/XLSX headers
        $exportRow = $this->enforcer->sanitizeRecord('sales.deal', $record, $policy, isExportContext: true, isRagContext: false);
        self::assertArrayNotHasKey('margin', $exportRow);
        self::assertArrayNotHasKey('meta', $exportRow);
        self::assertSame('77****9012', $exportRow['inn']);

        $exportHeaders = $this->enforcer->exportHeaders(['id', 'title', 'inn', 'margin'], $policy, isRagContext: false);
        self::assertSame(['id', 'title', 'inn'], $exportHeaders);
        self::assertNotContains('margin', $exportHeaders);

        // 4. RAG projection: BOTH Hidden AND Masked are completely absent (only >= ReadOnly allowed!)
        $ragRow = $this->enforcer->sanitizeRecord('sales.deal', $record, $policy, isExportContext: true, isRagContext: true);
        self::assertArrayNotHasKey('margin', $ragRow);
        self::assertArrayNotHasKey('inn', $ragRow);
        self::assertArrayNotHasKey('meta', $ragRow);
        self::assertSame('Alpha Deal', $ragRow['title']);

        $ragHeaders = $this->enforcer->exportHeaders(['id', 'title', 'inn', 'margin'], $policy, isRagContext: true);
        self::assertSame(['id', 'title'], $ragHeaders);
    }

    /**
     * @return iterable<string, array{string, mixed}>
     */
    public static function restrictedPatchPayloads(): iterable
    {
        yield 'Hidden field with exact stored value (equality oracle attempt)' => ['margin', '42.50'];
        yield 'Hidden field with guessed value' => ['margin', '99.99'];
        yield 'Masked field with exact stored value' => ['inn', '7707089012'];
        yield 'Masked field with masked string ***' => ['inn', '***'];
        yield 'Masked field with formatted mask 77****9012' => ['inn', '77****9012'];
        yield 'ReadOnly field with exact stored value' => ['code', 'DEAL-2026-001'];
    }

    #[DataProvider('restrictedPatchPayloads')]
    public function testNegativeWriteAntiOracleDeniesPatchInTx0WithZeroDbQueries(string $field, mixed $value): void
    {
        $policy = [
            'title' => FieldPolicyMode::ReadWrite,
            'code' => FieldPolicyMode::ReadOnly,
            'inn' => ['mode' => FieldPolicyMode::Masked, 'mask_pattern' => 'inn'],
            'margin' => FieldPolicyMode::Hidden,
        ];

        $db = new class implements ConnectionInterface {
            public int $begins = 0;
            public int $queries = 0;

            public function table($table, $as = null)
            {
                throw new RuntimeException('Must not touch DB.');
            }

            public function raw($value)
            {
                throw new RuntimeException('Must not touch DB.');
            }

            public function selectOne($query, $bindings = [], $useReadPdo = true)
            {
                $this->queries++;

                return ['binding_ok' => true, 'backend_pid' => 1];
            }

            public function scalar($query, $bindings = [], $useReadPdo = true)
            {
                $this->queries++;

                return null;
            }

            public function select($query, $bindings = [], $useReadPdo = true, array $fetchUsing = [])
            {
                $this->queries++;

                return [];
            }

            public function cursor($query, $bindings = [], $useReadPdo = true, array $fetchUsing = [])
            {
                $this->queries++;
                yield from [];
            }

            public function insert($query, $bindings = [])
            {
                $this->queries++;

                return true;
            }

            public function update($query, $bindings = [])
            {
                $this->queries++;

                return 0;
            }

            public function delete($query, $bindings = [])
            {
                $this->queries++;

                return 0;
            }

            public function statement($query, $bindings = [])
            {
                $this->queries++;

                return true;
            }

            public function affectingStatement($query, $bindings = [])
            {
                $this->queries++;

                return 0;
            }

            public function unprepared($query)
            {
                $this->queries++;

                return true;
            }

            public function prepareBindings(array $bindings)
            {
                return $bindings;
            }

            public function transaction(Closure $callback, $attempts = 1)
            {
                throw new RuntimeException('Must not touch DB.');
            }

            public function beginTransaction()
            {
                $this->begins++;
            }

            public function commit() {}

            public function rollBack() {}

            public function transactionLevel()
            {
                return 0;
            }

            public function pretend(Closure $callback)
            {
                return [];
            }

            public function getDatabaseName()
            {
                return 'zero_query_guard';
            }
        };

        $hook = new AccessControlFieldProjectionHook(
            enforcer: $this->enforcer,
            policyResolver: static fn (CompiledOperationSpec $op, object $ctx): array => [
                'entity_type' => 'sales.deal',
                'policy' => $policy,
            ],
        );

        $handlerSpy = new class {
            public int $calls = 0;

            /** @return array<string, mixed> */
            #[\NoDiscard]
            public function execute(object $input, object $ctx): array
            {
                $this->calls++;

                return [];
            }
        };

        $nowNs = 30_000_000_000_000;
        $pipeline = new OperationPipeline(
            hooks: new PipelineHooks(
                schemaValidatorFn: static function (array $decoded, array $schema): void {},
                scopeResolverFn: static fn (OperationRequestEnvelope $env, CompiledOperationSpec $s): ScopeContext => new ScopeContext(
                    gucPrefix: 'flexcrm',
                    accountId: 'acc-1',
                    incarnation: 'inc-1',
                    scopeId: 'cmp-1',
                    scopeMode: ScopeMode::Scoped,
                    visibleScopeIds: ['cmp-1'],
                    actorId: 'usr-1',
                    activeRoleId: 'rol-1',
                    searchPath: SchemaSearchPath::from('sales,ext'),
                ),
                tariffGateFn: static function (ScopeContext $sc, CompiledOperationSpec $s): void {},
                permissionGateFn: static function (ScopeContext $sc, CompiledOperationSpec $s, array $d): void {},
                flsWriteGuardFn: static function (ScopeContext $sc, CompiledOperationSpec $s, array $d): void {},
                confirmationGateFn: static function (ScopeContext $sc, CompiledOperationSpec $s, array $d, ?string $t): void {},
                rateLimiterFn: static function (ScopeContext $sc, CompiledOperationSpec $s): void {},
                epochFenceVerifierFn: static function (ConnectionInterface $tx, ScopeContext $sc): void {},
                idempotencyFenceFn: static fn (ConnectionInterface $tx, ScopeContext $sc, CompiledOperationSpec $s, string $k, string $dg): ?OperationResultEnvelope => null,
                idempotencyStoreFn: static function (ConnectionInterface $tx, ScopeContext $sc, CompiledOperationSpec $s, string $k, string $dg, OperationResultEnvelope $r): void {},
                inputHydratorFn: static fn (string $cls, array $in): object => (object) $in,
                handlerResolverFn: static fn (string $cls): object => $handlerSpy,
                flsReadProjectorFn: static fn (ScopeContext $sc, CompiledOperationSpec $s, array $raw): array => $raw,
                dirtySetSignalerFn: static function (ScopeContext $sc, CompiledOperationSpec $s): void {},
                monotonicClockNsFn: static fn (): int => $nowNs,
            ),
            connection: $db,
            fieldProjectionHook: $hook,
        );

        $spec = new CompiledOperationSpec(
            operationId: 'sales.deal.update',
            handlerClass: 'Sales\\UpdateDealAction',
            inputClass: 'Sales\\UpdateDealInput',
            outputClass: 'Sales\\DealOutput',
            mutation: true,
            idempotencyPolicy: 'required_24h',
            hitlPolicy: 'none',
            transactional: true,
            defaultTimeoutMs: 5_000,
            rest: ['method' => 'PATCH', 'path' => '/api/v1/sales/deals/{dealId}', 'routeBindings' => ['dealId' => 'dealId']],
        );

        $envelope = new OperationRequestEnvelope(
            channel: OperationChannel::REST,
            rawJsonBody: json_encode([$field => $value], JSON_THROW_ON_ERROR),
            routeParams: ['dealId' => 'deal-1'],
            queryParams: [],
            headers: [],
            traceId: '2af7651916cd43dd8448eb211c80319e',
            deadlineMonotonicNs: $nowNs + 2_000 * 1_000_000,
            idempotencyKey: 'fls-update',
        );

        try {
            $res = $pipeline->execute($spec, $envelope);
            self::fail(sprintf('Expected 403 access.fls_field_write_denied for field "%s", got %d.', $field, $res->httpStatus));
        } catch (DomainProblem $problem) {
            self::assertSame(403, $problem->httpStatus());
            self::assertSame('access.fls_field_write_denied', $problem->errorCode);
            self::assertSame($field, $problem->context['field'] ?? null);
            self::assertStringNotContainsString((string) $value, $problem->getMessage());
        }

        self::assertSame(0, $db->begins, 'Write anti-oracle must abort in Tx0 before opening Tx1.');
        self::assertSame(0, $db->queries, 'Write anti-oracle must execute with 0 SQL queries to DB.');
        self::assertSame(0, $handlerSpy->calls, 'Target record handler must never execute.');
    }

    public function testNegativeBulkUpdateRejectsEntireBatchOnAnyRestrictedField(): void
    {
        $policy = [
            'title' => FieldPolicyMode::ReadWrite,
            'margin' => FieldPolicyMode::Hidden,
        ];

        try {
            $this->enforcer->assertBatchWritableOrFail('sales.deal', [
                ['title' => 'Row 1'],
                ['title' => 'Row 2', 'margin' => '10.00'],
            ], $policy);
            self::fail('Expected batch rejection with 403 access.fls_field_write_denied.');
        } catch (DomainProblem $problem) {
            self::assertSame(403, $problem->httpStatus());
            self::assertSame('access.fls_field_write_denied', $problem->errorCode);
        }
    }

    /**
     * @return iterable<string, array{FieldPolicyMode}>
     */
    public static function restrictedStageModes(): iterable
    {
        yield 'Hidden required_on_stage' => [FieldPolicyMode::Hidden];
        yield 'Masked required_on_stage' => [FieldPolicyMode::Masked];
        yield 'ReadOnly required_on_stage' => [FieldPolicyMode::ReadOnly];
    }

    #[DataProvider('restrictedStageModes')]
    public function testNegativeStageTransitionEmptyRestrictedRequiredFieldReturns422WithoutValue(FieldPolicyMode $mode): void
    {
        $policy = [
            'stage_id' => FieldPolicyMode::ReadWrite,
            'approval_budget' => $mode === FieldPolicyMode::Masked
                ? ['mode' => FieldPolicyMode::Masked, 'mask_pattern' => 'margin']
                : $mode,
        ];

        try {
            $this->enforcer->assertWritableOrFail(
                entityType: 'sales.deal',
                providedFieldKeys: ['stage_id'],
                policy: $policy,
                isStageTransition: true,
                requiredOnStageKeys: ['approval_budget'],
            );
            self::fail('Expected 422 access.restricted_required_field.');
        } catch (DomainProblem $problem) {
            self::assertSame(422, $problem->httpStatus());
            self::assertSame('access.restricted_required_field', $problem->errorCode);
            self::assertSame('approval_budget', $problem->context['field'] ?? null);
            self::assertArrayNotHasKey('value', $problem->context);
        }
    }

    public function testStageTransitionReadWriteRequiredFieldRequiresValueAndPassesWhenProvided(): void
    {
        $policy = [
            'stage_id' => FieldPolicyMode::ReadWrite,
            'close_reason' => FieldPolicyMode::ReadWrite,
        ];

        try {
            $this->enforcer->assertWritableOrFail(
                entityType: 'sales.deal',
                providedFieldKeys: ['stage_id'],
                policy: $policy,
                isStageTransition: true,
                requiredOnStageKeys: ['close_reason'],
            );
            self::fail('Expected 422 validation.required_on_stage.');
        } catch (DomainProblem $problem) {
            self::assertSame(422, $problem->httpStatus());
            self::assertSame('validation.required_on_stage', $problem->errorCode);
        }

        // Passes when provided
        $this->enforcer->assertWritableOrFail(
            entityType: 'sales.deal',
            providedFieldKeys: ['stage_id', 'close_reason'],
            policy: $policy,
            isStageTransition: true,
            requiredOnStageKeys: ['close_reason'],
        );
        $this->addToAssertionCount(1);
    }

    public function testNegativeMandatorySystemVisibleFieldsCannotBeHiddenOrMasked(): void
    {
        foreach (FieldPolicyEnforcer::MANDATORY_SYSTEM_VISIBLE_FIELDS as $systemField) {
            foreach ([FieldPolicyMode::Hidden, FieldPolicyMode::Masked] as $mode) {
                try {
                    $this->enforcer->assertRolePolicyPreservesSystemFields([$systemField => $mode]);
                    self::fail(sprintf('Expected rejection for mandatory system field "%s" set to "%s".', $systemField, $mode->value));
                } catch (DomainProblem $problem) {
                    self::assertSame(422, $problem->httpStatus());
                    self::assertSame('access.system_field_cannot_be_restricted', $problem->errorCode);
                }
            }
        }
    }
}
