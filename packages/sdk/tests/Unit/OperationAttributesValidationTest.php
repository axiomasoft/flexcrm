<?php

declare(strict_types=1);

namespace FlexCrm\Sdk\Tests\Unit;

use Attribute;
use Closure;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\ExposeWire;
use FlexCrm\Sdk\Attributes\FromQuery;
use FlexCrm\Sdk\Attributes\FromRoute;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Events\ConsumerRegistration;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Sdk\Operations\OperationDescriptor;
use FlexCrm\Sdk\ValueObjects\DateRangeValue;
use FlexCrm\Sdk\ValueObjects\MoneyString;
use FlexCrm\Sdk\ValueObjects\UuidV7;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionObject;

final class OperationAttributesValidationTest extends TestCase
{
    private const string ACCOUNT_ID = '0190f1b2-3c4d-7e5f-8a6b-1c2d3e4f5a6b';

    private const string ACTOR_ID = '0190f1b2-3c4d-7e5f-9a6b-1c2d3e4f5a6c';

    private const string OPERATION_ID = '0190f1b2-3c4d-7e5f-aa6b-1c2d3e4f5a6d';

    private const string TRACEPARENT = '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01';

    private const string CONTRACT_HASH = 'jcs-sha256-v1:9f86d081884c7d659a2feaa0c55ad015a3bf4f1b2b0b822cd15d6c15b0f00a08';

    public function test_canonical_operation_attributes_construct(): void
    {
        $operation = new Operation('sales.deal.move_stage', mutation: true, idempotency: IdempotencyPolicy::REQUIRED_JCS_24H);
        self::assertSame('sales.deal.move_stage', $operation->id);
        self::assertTrue($operation->mutation);
        self::assertSame(IdempotencyPolicy::REQUIRED_JCS_24H, $operation->idempotency);
        self::assertSame(HitlPolicy::NONE, $operation->hitl);
        self::assertTrue($operation->transactional);
        self::assertSame(5000, $operation->defaultTimeoutMs);
        self::assertSame('v1', $operation->version);
        self::assertSame(86_400, $operation->idempotency->retentionSeconds());

        $v2Operation = new Operation(
            id: 'sales.deal.list',
            summary: 'List deals',
            idempotency: IdempotencyPolicy::NONE,
            hitl: HitlPolicy::NONE,
            version: 'v2',
        );
        self::assertSame('v2', $v2Operation->version);
        self::assertFalse($v2Operation->mutation);

        $rest = new ExposeRest(HttpMethod::POST, '/api/v1/sales/deals/{id}/stage', successStatus: 200);
        self::assertSame(HttpMethod::POST, $rest->method);
        self::assertSame('v1', $rest->version);
        self::assertSame([], $rest->middleware);

        $wire = new ExposeWire('/internal/v1/sales/deals/move-stage', ['crm', 'ai'], minCallerBudgetMs: 201, minReceiverBudgetMs: 151);
        self::assertSame(['crm', 'ai'], $wire->allowedCallers);
        self::assertTrue($wire->mutation);
        self::assertSame(HttpMethod::POST, $wire->method);
        self::assertTrue($wire->allowsCaller('ai'));
        self::assertFalse($wire->allowsCaller('feed'));

        $readWire = new ExposeWire(path: '/internal/v1/sales/deals/get', allowedCallers: ['crm'], mutation: false);
        self::assertFalse($readWire->mutation);

        $mcp = new ExposeMcp('sales_move_deal_stage', 'Move deal stage');
        self::assertSame('sales_move_deal_stage', $mcp->name);
        self::assertFalse($mcp->readOnlyHint);
        self::assertFalse($mcp->openWorldHint);

        $openWorldMcp = new ExposeMcp('egress_fetch_webhook', 'Fetch external webhook', openWorldHint: true);
        self::assertTrue($openWorldMcp->openWorldHint);

        $entitlement = new RequiresEntitlement(appSlot: 'app:construction', requiresUserSeat: true);
        self::assertSame('app:construction', $entitlement->appSlot);
        self::assertTrue($entitlement->requiresUserSeat);

        $feature = new RequiresEntitlement(featureKey: 'sales.pipelines.limit', quotaKey: 'sales.pipelines');
        self::assertSame('sales.pipelines.limit', $feature->featureKey);

        $permission = new RequiresPermission('sales.deals.update');
        self::assertSame('sales.deals.update', $permission->permissionKey);
        self::assertNull($permission->resourceParam);

        self::assertSame('dealId', (new FromRoute('dealId'))->name);
        self::assertNull((new FromQuery())->name);
    }

    public function test_attributes_are_read_from_a_scenario_class_via_reflection(): void
    {
        $scenario = new #[Operation('sales.deal.move_stage', mutation: true, idempotency: IdempotencyPolicy::REQUIRED_JCS_24H)]
            #[ExposeRest(HttpMethod::POST, '/api/v1/sales/deals/{id}/stage', successStatus: 200)]
            #[ExposeWire('/internal/v1/sales/deals/move-stage', ['crm', 'ai'], minCallerBudgetMs: 201, minReceiverBudgetMs: 151)]
            #[ExposeMcp('sales_move_deal_stage', 'Move deal stage')]
            #[RequiresEntitlement(appSlot: 'app:construction', requiresUserSeat: true)]
            #[RequiresEntitlement(featureKey: 'sales.deals.enabled')]
            #[RequiresPermission('sales.deals.update')]
            class {
                public function __construct(#[FromRoute('id')] public string $dealId = '') {}
            };

        $instances = [];
        foreach ((new ReflectionObject($scenario))->getAttributes() as $attribute) {
            $instances[] = $attribute->newInstance();
        }

        self::assertCount(7, $instances);
        self::assertInstanceOf(Operation::class, $instances[0]);
        self::assertInstanceOf(ExposeRest::class, $instances[1]);
        self::assertInstanceOf(ExposeWire::class, $instances[2]);
        self::assertInstanceOf(ExposeMcp::class, $instances[3]);
        self::assertInstanceOf(RequiresEntitlement::class, $instances[4]);
        self::assertInstanceOf(RequiresEntitlement::class, $instances[5]);
        self::assertInstanceOf(RequiresPermission::class, $instances[6]);

        $parameter = (new ReflectionObject($scenario))->getConstructor()?->getParameters()[0] ?? null;
        self::assertNotNull($parameter);
        $fromRoute = $parameter->getAttributes(FromRoute::class)[0]->newInstance();
        self::assertSame('id', $fromRoute->name);
    }

    public function test_invalid_attribute_on_a_scenario_class_fails_on_instantiation(): void
    {
        $scenario = new #[ExposeMcp('sales.move_deal_stage', 'Move deal stage')] class {};
        $attribute = (new ReflectionObject($scenario))->getAttributes(ExposeMcp::class)[0];

        $this->expectException(InvalidArgumentException::class);
        $attribute->newInstance();
    }

    /**
     * @return iterable<string, array{class-string, int}>
     */
    public static function attributeTargets(): iterable
    {
        yield 'Operation' => [Operation::class, Attribute::TARGET_CLASS];
        yield 'ExposeRest' => [ExposeRest::class, Attribute::TARGET_CLASS];
        yield 'ExposeWire' => [ExposeWire::class, Attribute::TARGET_CLASS];
        yield 'ExposeMcp' => [ExposeMcp::class, Attribute::TARGET_CLASS];
        yield 'RequiresEntitlement' => [RequiresEntitlement::class, Attribute::TARGET_CLASS | Attribute::IS_REPEATABLE];
        yield 'RequiresPermission' => [RequiresPermission::class, Attribute::TARGET_CLASS | Attribute::IS_REPEATABLE];
        yield 'FromRoute' => [FromRoute::class, Attribute::TARGET_PROPERTY | Attribute::TARGET_PARAMETER];
        yield 'FromQuery' => [FromQuery::class, Attribute::TARGET_PROPERTY | Attribute::TARGET_PARAMETER];
    }

    /**
     * @param class-string $class
     */
    #[DataProvider('attributeTargets')]
    public function test_attribute_classes_are_final_readonly_with_exact_targets(string $class, int $flags): void
    {
        $reflection = new ReflectionClass($class);
        self::assertTrue($reflection->isFinal());
        self::assertTrue($reflection->isReadOnly());

        $declarations = $reflection->getAttributes(Attribute::class);
        self::assertCount(1, $declarations);
        self::assertSame($flags, $declarations[0]->newInstance()->flags);
    }

    public function test_enums_carry_canonical_backing_values(): void
    {
        self::assertSame(['GET', 'POST', 'PUT', 'PATCH', 'DELETE'], array_map(static fn (HttpMethod $m): string => $m->value, HttpMethod::cases()));
        self::assertSame(
            ['none', 'optional', 'required_jcs_24h', 'required_jcs_7d', 'required_jcs_30d'],
            array_map(static fn (IdempotencyPolicy $p): string => $p->value, IdempotencyPolicy::cases()),
        );
        self::assertSame(
            ['none', 'optional_elicitation', 'required_confirmation_gate'],
            array_map(static fn (HitlPolicy $p): string => $p->value, HitlPolicy::cases()),
        );
        self::assertTrue(HttpMethod::GET->isSafe());
        self::assertFalse(HttpMethod::POST->isSafe());
        self::assertTrue(HitlPolicy::REQUIRED_CONFIRMATION_GATE->requiresConfirmation());
    }

    public function test_operation_context_canonicalizes_lists_and_computes_budget(): void
    {
        $context = self::context(['b', 'a', 'b'], ['app:construction', 'plan:base', 'app:construction']);

        self::assertSame(['a', 'b'], $context->visibleCompanyIds);
        self::assertSame(['app:construction', 'plan:base'], $context->licensedAppSlots);
        self::assertTrue($context->hasLicensedAppSlot('app:construction'));
        self::assertFalse($context->hasLicensedAppSlot('app:hospitality'));

        self::assertSame(1000, $context->remainingBudgetMs(1_000_000_000));
        self::assertSame(0, $context->remainingBudgetMs(3_000_000_000));
        self::assertFalse($context->isExpired(1_999_999_999));
        self::assertTrue($context->isExpired(2_000_000_000));

        $maxLabel = str_repeat('a', 255);
        $maxDepth = implode('.', array_fill(0, 64, 'n'));
        self::assertSame($maxLabel, self::context([], [], orgScopeLtree: $maxLabel)->orgScopeLtree);
        self::assertSame($maxDepth, self::context([], [], orgScopeLtree: $maxDepth)->orgScopeLtree);
    }

    public function test_operation_context_requires_active_company_to_be_visible(): void
    {
        $company = UuidV7::fromString(self::ACCOUNT_ID);
        $context = new OperationContext(
            accountId: UuidV7::fromString(self::ACCOUNT_ID),
            activeCompanyId: $company,
            companyMode: 'single',
            visibleCompanyIds: [self::ACCOUNT_ID],
            actorUserId: UuidV7::fromString(self::ACTOR_ID),
            activeRoleId: null,
            orgScopeLtree: 'root.sales',
            licensedAppSlots: [],
            policyEpoch: 3,
            operationId: UuidV7::fromString(self::OPERATION_ID),
            idempotencyKey: 'idem-1',
            traceparent: self::TRACEPARENT,
            deadlineMonotonicNs: 5_000_000,
            channel: 'wire',
            callerCell: 'crm',
        );
        self::assertSame('crm', $context->callerCell);

        $this->expectException(InvalidArgumentException::class);
        self::context(['b'], [], activeCompanyId: $company);
    }

    public function test_value_objects_construct(): void
    {
        $money = MoneyString::of('12500.50', 'RUB');
        self::assertSame('12500.50', $money->amount);
        self::assertSame('RUB', $money->currency);
        self::assertFalse($money->isNegative());
        self::assertTrue(MoneyString::of('-0.01', 'USD')->isNegative());

        $uuid = UuidV7::fromString(self::ACCOUNT_ID);
        self::assertSame(self::ACCOUNT_ID, $uuid->toString());
        self::assertSame(self::ACCOUNT_ID, (string) $uuid);
        self::assertTrue($uuid->equals(UuidV7::fromString(self::ACCOUNT_ID)));
        self::assertFalse($uuid->equals(UuidV7::fromString(self::ACTOR_ID)));

        $range = new DateRangeValue('2026-01-01', '2026-12-31T23:59:59+03:00');
        self::assertTrue($range->containsIso('2026-06-15'));
        self::assertFalse($range->containsIso('2027-01-01'));
        self::assertSame('2026-01-01', $range->start()->format('Y-m-d'));

        $utcRange = new DateRangeValue('2026-01-01T00:00:00Z', '2026-01-02T00:00:00Z');
        self::assertTrue($utcRange->containsIso('2026-01-01T12:30:00+00:00'));

        $sameDay = new DateRangeValue('2026-03-01', '2026-03-01');
        self::assertSame($sameDay->startIso, $sameDay->endIso);
    }

    public function test_operation_descriptor_and_consumer_registration_construct(): void
    {
        $descriptor = self::descriptor('FlexCrm\\Modules\\Sales\\Application\\Actions\\MoveDealStageAction');
        self::assertSame('sales.deal.move_stage', $descriptor->id());
        self::assertCount(1, $descriptor->permissions);

        $acronymQuery = self::readDescriptor('FlexCrm\\Modules\\Sales\\Application\\Queries\\FetchURLQuery');
        self::assertSame('sales.deal.get', $acronymQuery->id());

        $acronymAction = self::descriptor('FlexCrm\\Modules\\Sales\\Application\\Actions\\SyncSSOAction');
        self::assertSame('sales.deal.move_stage', $acronymAction->id());

        $consumer = new ConsumerRegistration('sales.entity_merged', 'core.entity.merged.v1', 'FlexCrm\\Modules\\Sales\\Application\\Consumers\\EntityMergedConsumer');
        self::assertSame(50, $consumer->maxBatchSize);
        self::assertTrue($consumer->orderedByAggregate);
    }

    /**
     * @return iterable<string, array{Closure(): mixed}>
     */
    public static function invalidDeclarations(): iterable
    {
        yield 'mcp name with dot' => [static fn (): mixed => new ExposeMcp('sales.move_deal_stage', 'Move deal stage')];
        yield 'mcp name with mcp__ prefix' => [static fn (): mixed => new ExposeMcp('mcp__sales_deal', 'Move deal stage')];
        yield 'mcp name longer than 64' => [static fn (): mixed => new ExposeMcp(str_repeat('a', 65), 'Move deal stage')];
        yield 'mcp name tsk_ prefix' => [static fn (): mixed => new ExposeMcp('tsk_create_task', 'Create task')];
        yield 'mcp name comms_ prefix' => [static fn (): mixed => new ExposeMcp('comms_send', 'Send')];
        yield 'mcp name soc_ prefix' => [static fn (): mixed => new ExposeMcp('soc_post_create', 'Post')];
        yield 'mcp empty description' => [static fn (): mixed => new ExposeMcp('sales_get_deal', '  ')];
        yield 'mcp read-only and destructive' => [static fn (): mixed => new ExposeMcp('sales_get_deal', 'Get', readOnlyHint: true, destructiveHint: true)];

        yield 'wire blind invoke' => [static fn (): mixed => new ExposeWire('/operations/invoke', ['crm'])];
        yield 'wire blind invoke under internal' => [static fn (): mixed => new ExposeWire('/internal/v1/operations/invoke', ['crm'])];
        yield 'wire comms caller' => [static fn (): mixed => new ExposeWire('/internal/v1/crm/deals/get', ['comms'])];
        yield 'wire verticals caller' => [static fn (): mixed => new ExposeWire('/internal/v1/crm/deals/get', ['verticals'])];
        yield 'wire unknown caller' => [static fn (): mixed => new ExposeWire('/internal/v1/crm/deals/get', ['billing'])];
        yield 'wire empty callers' => [static fn (): mixed => new ExposeWire('/internal/v1/crm/deals/get', [])];
        yield 'wire duplicate callers' => [static fn (): mixed => new ExposeWire('/internal/v1/crm/deals/get', ['crm', 'crm'])];
        yield 'wire budgets below floor' => [static fn (): mixed => new ExposeWire('/internal/v1/crm/deals/get', ['crm'], minCallerBudgetMs: 150, minReceiverBudgetMs: 100)];
        yield 'wire caller not above receiver' => [static fn (): mixed => new ExposeWire('/internal/v1/crm/deals/get', ['crm'], minCallerBudgetMs: 201, minReceiverBudgetMs: 201)];
        yield 'wire non v1 path' => [static fn (): mixed => new ExposeWire('/internal/v2/crm/deals/get', ['crm'])];

        yield 'rest under internal' => [static fn (): mixed => new ExposeRest(HttpMethod::GET, '/internal/v1/crm/deals')];
        yield 'rest relative path' => [static fn (): mixed => new ExposeRest(HttpMethod::GET, 'api/v1/deals')];
        yield 'rest non-2xx status' => [static fn (): mixed => new ExposeRest(HttpMethod::POST, '/api/v1/deals', successStatus: 302)];

        yield 'entitlement nested slot' => [static fn (): mixed => new RequiresEntitlement(appSlot: 'app:construction:external_seat')];
        yield 'entitlement seat without slot' => [static fn (): mixed => new RequiresEntitlement(requiresUserSeat: true)];
        yield 'entitlement seat with feature only' => [static fn (): mixed => new RequiresEntitlement(featureKey: 'sales.deals.enabled', requiresUserSeat: true)];
        yield 'entitlement empty' => [static fn (): mixed => new RequiresEntitlement()];
        yield 'entitlement bad feature key' => [static fn (): mixed => new RequiresEntitlement(featureKey: 'sales.pipelines.max')];

        yield 'permission two segments' => [static fn (): mixed => new RequiresPermission('sales.update')];
        yield 'permission uppercase' => [static fn (): mixed => new RequiresPermission('Sales.deals.update')];

        yield 'operation bad id' => [static fn (): mixed => new Operation('Sales.Deal', mutation: false)];
        yield 'operation bad version' => [static fn (): mixed => new Operation('sales.deal.get', mutation: false, version: '1.0')];
        yield 'operation timeout too low' => [static fn (): mixed => new Operation('sales.deal.get', mutation: false, defaultTimeoutMs: 200)];
        yield 'operation timeout too high' => [static fn (): mixed => new Operation('sales.deal.get', mutation: false, defaultTimeoutMs: 120_001)];
        yield 'mutation without idempotency' => [static fn (): mixed => new Operation('sales.deal.move_stage', mutation: true)];
        yield 'read with required idempotency' => [static fn (): mixed => new Operation('sales.deal.get', mutation: false, idempotency: IdempotencyPolicy::REQUIRED_JCS_7D)];

        yield 'money exponent' => [static fn (): mixed => MoneyString::of('1e5', 'RUB')];
        yield 'money decimal comma' => [static fn (): mixed => MoneyString::of('10,50', 'RUB')];
        yield 'money whitespace' => [static fn (): mixed => MoneyString::of(' 10.50', 'RUB')];
        yield 'money leading zero' => [static fn (): mixed => MoneyString::of('010.50', 'RUB')];
        yield 'money negative zero' => [static fn (): mixed => MoneyString::of('-0.00', 'RUB')];
        yield 'money lowercase currency' => [static fn (): mixed => MoneyString::of('10.50', 'rub')];

        yield 'uuid v4' => [static fn (): mixed => UuidV7::fromString('0190f1b2-3c4d-4e5f-8a6b-1c2d3e4f5a6b')];
        yield 'uuid uppercase' => [static fn (): mixed => UuidV7::fromString('0190F1B2-3C4D-7E5F-8A6B-1C2D3E4F5A6B')];
        yield 'uuid trailing newline' => [static fn (): mixed => UuidV7::fromString(self::ACCOUNT_ID."\n")];

        yield 'date range inverted' => [static fn (): mixed => new DateRangeValue('2026-12-31', '2026-01-01')];
        yield 'date range impossible date' => [static fn (): mixed => new DateRangeValue('2026-02-30', '2026-03-01')];
        yield 'date range free text' => [static fn (): mixed => new DateRangeValue('yesterday', '2026-03-01')];
        yield 'date range embedded nul date' => [static fn (): mixed => new DateRangeValue("2026-01-01\0", '2026-03-01')];
        yield 'date range embedded nul atom' => [static fn (): mixed => new DateRangeValue('2026-01-01', "2026-03-01T00:00:00Z\0")];
        yield 'date range unpadded date' => [static fn (): mixed => new DateRangeValue('2026-1-1', '2026-03-01')];
        yield 'date range unpadded atom' => [static fn (): mixed => new DateRangeValue('2026-1-1T00:00:00Z', '2026-03-01')];
        yield 'date range atom named tz' => [static fn (): mixed => new DateRangeValue('2026-01-01T00:00:00UTC', '2026-03-01')];
        yield 'date range atom offset no colon' => [static fn (): mixed => new DateRangeValue('2026-01-01T00:00:00+0300', '2026-03-01')];
        yield 'date range atom impossible offset' => [static fn (): mixed => new DateRangeValue('2026-01-01T00:00:00+25:00', '2026-03-01')];
        yield 'date range trailing newline' => [static fn (): mixed => new DateRangeValue("2026-01-01\n", '2026-03-01')];

        yield 'descriptor command handler' => [static fn (): mixed => self::descriptor('Foo\\DealCommandHandler')];
        yield 'descriptor query handler' => [static fn (): mixed => self::descriptor('Foo\\DealQueryHandler')];
        yield 'descriptor operation suffix' => [static fn (): mixed => self::descriptor('Foo\\MoveDealStageOperation')];
        yield 'descriptor bare action' => [static fn (): mixed => self::descriptor('Foo\\Action')];
        yield 'descriptor bare query' => [static fn (): mixed => self::readDescriptor('Foo\\Query')];
        yield 'descriptor mutation as query' => [static fn (): mixed => self::descriptor('Foo\\MoveDealStageQuery')];

        yield 'consumer bad name' => [static fn (): mixed => new ConsumerRegistration('SalesConsumer', 'core.entity.merged.v1', 'Foo\\Bar')];
        yield 'consumer batch too large' => [static fn (): mixed => new ConsumerRegistration('sales.merged', 'core.entity.merged.v1', 'Foo\\Bar', maxBatchSize: 501)];
        yield 'consumer batch zero' => [static fn (): mixed => new ConsumerRegistration('sales.merged', 'core.entity.merged.v1', 'Foo\\Bar', maxBatchSize: 0)];

        yield 'context bad channel' => [static fn (): mixed => self::context([], [], channel: 'http')];
        yield 'context wire without caller' => [static fn (): mixed => self::context([], [], channel: 'wire')];
        yield 'context comms caller' => [static fn (): mixed => self::context([], [], channel: 'wire', callerCell: 'comms')];
        yield 'context verticals caller' => [static fn (): mixed => self::context([], [], channel: 'wire', callerCell: 'verticals')];
        yield 'context ltree label too long' => [static fn (): mixed => self::context([], [], orgScopeLtree: str_repeat('a', 256))];
        yield 'context ltree too deep' => [static fn (): mixed => self::context([], [], orgScopeLtree: implode('.', array_fill(0, 65, 'n')))];
        yield 'context ltree unbounded' => [static fn (): mixed => self::context([], [], orgScopeLtree: str_repeat('a.', 20000).'a')];
        yield 'context bad slot' => [static fn (): mixed => self::context([], ['app:construction:external_seat'])];
        yield 'context bad traceparent' => [static fn (): mixed => self::context([], [], traceparent: '00-00000000000000000000000000000000-00f067aa0ba902b7-01')];
        yield 'context negative clock' => [static fn (): mixed => self::context([], [])->remainingBudgetMs(-1)];
    }

    /**
     * @param Closure(): mixed $factory
     */
    #[DataProvider('invalidDeclarations')]
    public function test_invalid_declarations_are_rejected(Closure $factory): void
    {
        $this->expectException(InvalidArgumentException::class);
        $factory();
    }

    /**
     * @param list<string> $visibleCompanyIds
     * @param list<string> $licensedAppSlots
     */
    private static function context(
        array $visibleCompanyIds,
        array $licensedAppSlots,
        string $channel = 'rest',
        ?string $callerCell = null,
        string $traceparent = self::TRACEPARENT,
        ?UuidV7 $activeCompanyId = null,
        ?string $orgScopeLtree = null,
    ): OperationContext {
        return new OperationContext(
            accountId: UuidV7::fromString(self::ACCOUNT_ID),
            activeCompanyId: $activeCompanyId,
            companyMode: 'multi',
            visibleCompanyIds: $visibleCompanyIds,
            actorUserId: UuidV7::fromString(self::ACTOR_ID),
            activeRoleId: null,
            orgScopeLtree: $orgScopeLtree,
            licensedAppSlots: $licensedAppSlots,
            policyEpoch: 1,
            operationId: UuidV7::fromString(self::OPERATION_ID),
            idempotencyKey: null,
            traceparent: $traceparent,
            deadlineMonotonicNs: 2_000_000_000,
            channel: $channel,
            callerCell: $callerCell,
        );
    }

    private static function descriptor(string $handlerClass): OperationDescriptor
    {
        return new OperationDescriptor(
            operation: new Operation('sales.deal.move_stage', mutation: true, idempotency: IdempotencyPolicy::REQUIRED_JCS_24H),
            handlerClass: $handlerClass,
            inputClass: 'FlexCrm\\Modules\\Sales\\Application\\Actions\\MoveDealStageInput',
            outputClass: 'FlexCrm\\Modules\\Sales\\Application\\Actions\\MoveDealStageOutput',
            rest: new ExposeRest(HttpMethod::POST, '/api/v1/sales/deals/{id}/stage'),
            wire: new ExposeWire('/internal/v1/sales/deals/move-stage', ['crm', 'ai']),
            mcp: new ExposeMcp('sales_move_deal_stage', 'Move deal stage'),
            entitlements: [new RequiresEntitlement(featureKey: 'sales.deals.enabled')],
            permissions: [new RequiresPermission('sales.deals.update')],
            inputSchema: ['type' => 'object'],
            outputSchema: ['type' => 'object'],
            contractHash: self::CONTRACT_HASH,
        );
    }

    private static function readDescriptor(string $handlerClass): OperationDescriptor
    {
        return new OperationDescriptor(
            operation: new Operation('sales.deal.get', mutation: false),
            handlerClass: $handlerClass,
            inputClass: 'FlexCrm\\Modules\\Sales\\Application\\Queries\\GetDealInput',
            outputClass: 'FlexCrm\\Modules\\Sales\\Application\\Queries\\GetDealOutput',
            rest: new ExposeRest(HttpMethod::GET, '/api/v1/sales/deals/{id}'),
            wire: new ExposeWire('/internal/v1/sales/deals/get', ['crm', 'ai'], mutation: false),
            mcp: new ExposeMcp('sales_get_deal', 'Get deal', readOnlyHint: true),
            entitlements: [],
            permissions: [new RequiresPermission('sales.deals.read')],
            inputSchema: ['type' => 'object'],
            outputSchema: ['type' => 'object'],
            contractHash: self::CONTRACT_HASH,
        );
    }
}
