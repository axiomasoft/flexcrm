<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Tests\Unit;

use Closure;
use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Kernel\Entitlements\LocalEntityCapPort;
use FlexChassis\Kernel\Entitlements\PreparedEntityCap;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\Access\Contracts\AccessPipeline;
use FlexCrm\Modules\Access\Contracts\FieldPolicyEnforcer;
use FlexCrm\Modules\Access\Contracts\PreparedAuthorization;
use FlexCrm\Modules\Access\Contracts\ResolvedFieldPolicy;
use FlexCrm\Modules\Sales\Application\Company\Actions\ChangeCrmRecordAction;
use FlexCrm\Modules\Sales\Application\Company\Actions\CreateCrmRecordAction;
use FlexCrm\Modules\Sales\Application\Company\Actions\ReadCrmRecordsAction;
use FlexCrm\Modules\Sales\Application\Company\Services\CrmRecordAccess;
use FlexCrm\Modules\Sales\Application\Duplicate\Services\DuplicateMatcher;
use FlexCrm\Modules\Sales\Application\Merge\Services\EntityMergeService;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Sales\Domain\Problems\SalesProblems;
use FlexCrm\Modules\Sales\Contracts\CrmRecordRepository;
use FlexCrm\Modules\Sales\Contracts\DuplicateSearchRepository;
use FlexCrm\Modules\Sales\Contracts\DuplicateVisibility;
use FlexCrm\Modules\Sales\Contracts\EntityMergeRepository;
use FlexCrm\Modules\Sales\Contracts\IdempotencyRepository;
use FlexCrm\Modules\Sales\Contracts\MergeEventPublisher;
use FlexCrm\Modules\Sales\Contracts\RecordType;
use FlexCrm\Modules\Sales\Infrastructure\Access\CrmHttpBoundary;
use FlexCrm\Modules\Sales\Presentation\Http\Requests\CrmRecordRequest;
use Illuminate\Container\Container;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Facade;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\Factory;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;

require_once __DIR__.'/bootstrap.php';

final class CrmWriteHttpTest extends TestCase
{
    private ?Container $oldFacadeApp = null;

    protected function setUp(): void
    {
        $this->oldFacadeApp = Facade::getFacadeApplication();
        $container = new Container();
        $container->instance('validator', new Factory(new Translator(new ArrayLoader(), 'en'), $container));
        Facade::clearResolvedInstance('validator');
        Facade::setFacadeApplication($container);
    }

    protected function tearDown(): void
    {
        Facade::clearResolvedInstance('validator');
        Facade::setFacadeApplication($this->oldFacadeApp);
    }

    #[DataProvider('cardBodies')]
    public function testTwoCardsWithSameIdentifiersReturnCreated(RecordType $type, string $body, array $expected): void
    {
        $records = $this->createMock(CrmRecordRepository::class);
        $records->expects($this->exactly(2))->method('create')->with($type, 'company', $this->callback(
            static fn (array $fields): bool => array_intersect_key($fields, $expected) === $expected,
        ))->willReturnOnConsecutiveCalls(['id' => 'first'], ['id' => 'second']);
        $endpoint = $this->endpoint($type, $records);
        foreach (['first', 'second'] as $id) {
            $response = $endpoint->store(self::request($type, $body));
            self::assertSame(201, $response->getStatusCode());
            self::assertSame(['data' => ['id' => $id]], json_decode((string) $response->getContent(), true));
        }
    }

    public function testQuotaDenialReturnsRfc9457402WithoutCreatingRecord(): void
    {
        $records = $this->createMock(CrmRecordRepository::class);
        $records->expects($this->never())->method('create');
        $endpoint = $this->endpoint(RecordType::Pipeline, $records, quotaExceeded: true);
        $trace = str_repeat('a', 32);
        $request = self::request(RecordType::Pipeline, '{"name":"Pipeline","code":"default","entity_type":"deal"}', [
            'HTTP_TRACEPARENT' => "00-{$trace}-0123456789abcdef-01",
        ]);
        $response = (new CrmHttpBoundary())->handle($request, $endpoint->store(...));

        self::assertSame(402, $response->getStatusCode());
        $problem = json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('urn:flexcrm:error:quota_exceeded', $problem['type']);
        self::assertSame('quota_exceeded', $problem['error_code']);
        self::assertSame($trace, $problem['trace_id']);
        self::assertFalse($problem['retryable']);
        self::assertNotEmpty($problem['detail']);
    }

    public function testDuplicateJsonKeysAndNullBytesAreRejectedBeforeAuthorization(): void
    {
        $records = $this->createMock(CrmRecordRepository::class);
        $records->expects($this->never())->method('create');
        $endpoint = $this->endpoint(RecordType::Company, $records);
        $response = (new CrmHttpBoundary())->handle(
            self::request(RecordType::Company, '{"name":"First","name":"Second","entity_kind":"rf_org"}'),
            $endpoint->store(...),
        );
        self::assertSame(422, $response->getStatusCode());

        $bankEndpoint = $this->endpoint(RecordType::BankAccount, $records);
        $nullByte = (new CrmHttpBoundary())->handle(
            self::request(RecordType::BankAccount, '{"bank_name":"Alpha","bank_account":{"iban":"RU\\u00001"}}'),
            $bankEndpoint->store(...),
        );
        self::assertSame(422, $nullByte->getStatusCode());
    }

    public function testInvalidTerminalStageIsRejectedWith422(): void
    {
        $records = $this->createMock(CrmRecordRepository::class);
        $records->expects($this->never())->method('create');
        $endpoint = $this->endpoint(RecordType::Stage, $records);
        $response = (new CrmHttpBoundary())->handle(
            self::request(
                RecordType::Stage,
                '{"pipeline_id":"01900000-0000-7000-8000-000000000001","name":"Won","code":"won","semantics":"won","win_probability":50,"default_forecast_category":"closed_won"}',
            ),
            $endpoint->store(...),
        );

        self::assertSame(422, $response->getStatusCode());
    }

    public function testIdempotentReplayReturnsCachedResponseAndRejectsMismatchedPayload(): void
    {
        $records = $this->createMock(CrmRecordRepository::class);
        $records->expects($this->once())->method('create')->willReturn(['id' => 'created-once']);
        $endpoint = $this->endpoint(RecordType::Company, $records, idempotency: self::idempotencyStore());
        $body = '{"name":"Example","entity_kind":"rf_org"}';
        $headers = ['HTTP_IDEMPOTENCY_KEY' => 'idem-key-1'];
        $first = (new CrmHttpBoundary())->handle(self::request(RecordType::Company, $body, $headers), $endpoint->store(...));
        $replay = (new CrmHttpBoundary())->handle(self::request(RecordType::Company, $body, $headers), $endpoint->store(...));
        $conflict = (new CrmHttpBoundary())->handle(
            self::request(RecordType::Company, '{"name":"Other","entity_kind":"rf_org"}', $headers),
            $endpoint->store(...),
        );

        self::assertSame(201, $first->getStatusCode());
        self::assertSame(201, $replay->getStatusCode());
        self::assertSame(['data' => ['id' => 'created-once']], json_decode((string) $replay->getContent(), true));
        self::assertSame(409, $conflict->getStatusCode());
        self::assertSame('sales.idempotency_key_conflict', json_decode((string) $conflict->getContent(), true)['error_code']);
    }

    public function testArchiveReplays204AfterTheRecordIsArchived(): void
    {
        $row = ['id' => '018f1111-1111-7111-8111-111111111111', 'company_id' => 'company', 'archived_at' => null];
        $records = $this->createMock(CrmRecordRepository::class);
        $records->method('find')->willReturnCallback(
            static function (RecordType $type, string $id, bool $lock, bool $includeArchived) use (&$row): ?array {
                return $row['archived_at'] === null || $includeArchived ? $row : null;
            },
        );
        $records->expects($this->once())->method('change')
            ->with(RecordType::Contact, 'company', $row['id'], ['archived_at' => true])
            ->willReturnCallback(static function () use (&$row): array {
                $row['archived_at'] = '2026-04-01 10:00:00+00';

                return [];
            });
        $endpoint = $this->endpoint(RecordType::Contact, $records, idempotency: self::idempotencyStore());

        $boundary = new CrmHttpBoundary();
        $request = self::request(RecordType::Contact, '', ['HTTP_IDEMPOTENCY_KEY' => 'archive-1'], id: $row['id']);
        self::assertSame(204, $boundary->handle($request, $endpoint->archive(...))->getStatusCode());
        self::assertSame(204, $boundary->handle($request, $endpoint->archive(...))->getStatusCode());
        $newCommand = self::request(RecordType::Contact, '', ['HTTP_IDEMPOTENCY_KEY' => 'archive-2'], id: $row['id']);
        self::assertSame(404, $boundary->handle($newCommand, $endpoint->archive(...))->getStatusCode());
    }

    public function testMergeReplays204AfterTheVictimIsArchived(): void
    {
        $survivor = '018f1111-1111-7111-8111-111111111111';
        $victim = '018f2222-2222-7222-8222-222222222222';
        $defaults = ['company_id' => 'company', 'archived_at' => null, 'merged_into_id' => null];
        $rows = [$survivor => ['id' => $survivor] + $defaults, $victim => ['id' => $victim] + $defaults];
        $records = $this->createStub(CrmRecordRepository::class);
        $records->method('find')->willReturnCallback(
            static function (RecordType $type, string $id, bool $lock, bool $includeArchived) use (&$rows): ?array {
                return $rows[$id]['archived_at'] === null || $includeArchived ? $rows[$id] : null;
            },
        );
        $merges = $this->createMock(EntityMergeRepository::class);
        $merges->expects($this->once())->method('lockPair')->willReturn($rows);
        $merges->expects($this->once())->method('merge')->willReturnCallback(static function () use (&$rows, $survivor, $victim): int {
            $rows[$victim]['archived_at'] = '2026-04-01 10:00:00+00';
            $rows[$victim]['merged_into_id'] = $survivor;

            return 2;
        });
        $events = $this->createMock(MergeEventPublisher::class);
        $events->expects($this->once())->method('publish')->with(RecordType::Contact, $survivor, $victim, 2);
        $endpoint = $this->endpoint(RecordType::Contact, $records, idempotency: self::idempotencyStore(), merges: $merges, events: $events);

        $boundary = new CrmHttpBoundary();
        $body = json_encode(['survivor_id' => $survivor, 'victim_id' => $victim], JSON_THROW_ON_ERROR);
        $request = self::request(RecordType::Contact, $body, ['HTTP_IDEMPOTENCY_KEY' => 'merge-1']);
        self::assertSame(204, $boundary->handle($request, $endpoint->merge(...))->getStatusCode());
        self::assertSame(204, $boundary->handle($request, $endpoint->merge(...))->getStatusCode());
        $newCommand = self::request(RecordType::Contact, $body, ['HTTP_IDEMPOTENCY_KEY' => 'merge-2']);
        self::assertSame(404, $boundary->handle($newCommand, $endpoint->merge(...))->getStatusCode());
    }

    public function testHttpBoundaryMapsPlpgsqlAndRateLimitErrorsToRfc9457(): void
    {
        $boundary = new CrmHttpBoundary();
        $pdo = new PDOException('SQLSTATE[P0001]: quota_exceeded');
        $pdo->errorInfo = ['P0001', 7, 'quota_exceeded'];
        $quota = $boundary->handle(Request::create('/api/v1/crm'), static fn (): never => throw new QueryException('tenant', 'SELECT 1', [], $pdo));
        self::assertSame(402, $quota->getStatusCode());
        self::assertSame('urn:flexcrm:error:quota_exceeded', json_decode((string) $quota->getContent(), true)['type']);

        $lockPdo = new PDOException('SQLSTATE[55P03]');
        $lockPdo->errorInfo = ['55P03', 7, 'lock_not_available'];
        $lock = $boundary->handle(Request::create('/api/v1/crm'), static fn (): never => throw new QueryException('tenant', 'SELECT 1', [], $lockPdo));
        self::assertSame(409, $lock->getStatusCode());
        self::assertTrue(json_decode((string) $lock->getContent(), true)['retryable']);
        self::assertSame('1', $lock->headers->get('Retry-After'));

        $throttle = $boundary->handle(Request::create('/api/v1/crm'), static fn (): never => throw new TooManyRequestsHttpException(1));
        self::assertSame(429, $throttle->getStatusCode());
        self::assertSame('rate_limit_exceeded', json_decode((string) $throttle->getContent(), true)['error_code']);
    }

    public static function cardBodies(): iterable
    {
        yield 'company' => [RecordType::Company, '{"name":"Example","entity_kind":"rf_org","inn":"7707083893","kpp":"7707AZ001"}',
            ['inn' => '7707083893', 'kpp' => '7707AZ001']];
        yield 'contact' => [RecordType::Contact, '{"full_name":"Example","primary_phone":"+7 (495) 123-45-67"}',
            ['primary_phone' => '+74951234567']];
    }

    private function endpoint(
        RecordType $type,
        CrmRecordRepository $records,
        bool $quotaExceeded = false,
        ?IdempotencyRepository $idempotency = null,
        ?EntityMergeRepository $merges = null,
        ?MergeEventPublisher $events = null,
    ): CrmRecordRequest {
        $access = $this->createStub(AccessPipeline::class);
        $fields = $this->createStub(FieldPolicyEnforcer::class);
        $fields->method('projectRead')->willReturnCallback(static fn (ResolvedFieldPolicy $policy, array $row): array => $row);
        $insideTransaction = false;
        $permission = $type->permission('create');
        $authorization = new PreparedAuthorization(
            new stdClass(), 'account', 'company', 'actor', 'user', 'actor',
            'active-role', 'owner', 'session', 'assignment', 1, 1, 1, 1, 1, 1, $permission,
            ResolvedFieldPolicy::fromRules([]),
        );
        $access->method('prepare')->willReturnCallback(static function () use ($authorization, &$insideTransaction): PreparedAuthorization {
            self::assertFalse($insideTransaction);

            return $authorization;
        });
        $access->method('execute')->willReturnCallback(static function (PreparedAuthorization $auth, Closure $work) use (&$insideTransaction): mixed {
            $wasInsideTransaction = $insideTransaction;
            $insideTransaction = true;
            try {
                return $work();
            } finally {
                $insideTransaction = $wasInsideTransaction;
            }
        });
        $quota = $this->createStub(LocalEntityCapPort::class);
        $cap = $this->createStub(PreparedEntityCap::class);
        $quota->method('prepare')->willReturnCallback(static function () use ($cap, &$insideTransaction): PreparedEntityCap {
            self::assertFalse($insideTransaction);

            return $cap;
        });
        $cap->method('assertAndIncrement')->willReturnCallback(static function () use ($quotaExceeded, &$insideTransaction): void {
            self::assertTrue($insideTransaction);
            if ($quotaExceeded) {
                throw new WireError('quota_exceeded', 402, 'Quota reached.');
            }
        });
        $database = $this->createStub(ScopedDatabasePort::class);
        $database->method('run')->willReturnCallback(static fn (callable $work): mixed => $work());
        $recordAccess = new CrmRecordAccess($access, $database, $records);

        return new CrmRecordRequest(
            new CreateCrmRecordAction($access, $recordAccess, $records, $quota, $idempotency),
            new ChangeCrmRecordAction($access, $recordAccess, $records, $quota, $idempotency),
            new ReadCrmRecordsAction($access, $recordAccess, $records),
            new DuplicateMatcher($access, $this->createStub(DuplicateSearchRepository::class), $this->createStub(DuplicateVisibility::class)),
            new EntityMergeService($access, $recordAccess, $merges ?? $this->createStub(EntityMergeRepository::class),
                $events ?? $this->createStub(MergeEventPublisher::class), $quota, $idempotency),
            $fields,
        );
    }

    /** @param array<string, string> $server */
    private static function request(RecordType $type, string $body, array $server = [], ?string $id = null): Request
    {
        $request = Request::create('/api/v1/crm', 'POST', server: ['CONTENT_TYPE' => 'application/json'] + $server, content: $body);
        $request->setRouteResolver(static fn () => new class($type, $id)
        {
            public function __construct(private RecordType $type, private ?string $id) {}

            public function parameter(string $key): ?string
            {
                return match ($key) {
                    'crmType' => $this->type->value,
                    'id' => $this->id,
                    default => null,
                };
            }
        });

        return $request;
    }

    private static function idempotencyStore(): IdempotencyRepository
    {
        return new class implements IdempotencyRepository
        {
            /** @var array<string, array{hash: string, status: int, payload: array<string, mixed>}> */
            private array $store = [];

            public function begin(string $companyId, string $scope, string $key, string $inputHash): ?array
            {
                $slot = $companyId.'|'.$scope.'|'.$key;
                if (!isset($this->store[$slot])) {
                    $this->store[$slot] = ['hash' => $inputHash, 'status' => 102, 'payload' => []];

                    return null;
                }
                if ($this->store[$slot]['hash'] !== $inputHash) {
                    throw SalesProblems::fromCode('idempotency_key_conflict', 409, 'Idempotency-Key reused with different payload.');
                }

                return ['status' => $this->store[$slot]['status'], 'payload' => $this->store[$slot]['payload']];
            }

            public function complete(string $companyId, string $scope, string $key, int $status, array $payload): void
            {
                $slot = $companyId.'|'.$scope.'|'.$key;
                $this->store[$slot]['status'] = $status;
                $this->store[$slot]['payload'] = $payload;
            }
        };
    }
}
