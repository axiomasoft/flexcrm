<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Crm\Tests\Unit;

use Closure;
use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Kernel\Entitlements\LocalEntityCapPort;
use FlexChassis\Kernel\Entitlements\PreparedEntityCap;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\AccessControl\Contracts\AccessPipelinePort;
use FlexCrm\Modules\AccessControl\Contracts\FieldPolicyEnforcerPort;
use FlexCrm\Modules\AccessControl\Contracts\PreparedAuthorization;
use FlexCrm\Modules\AccessControl\Contracts\ResolvedFieldPolicy;
use FlexCrm\Modules\Crm\Application\Company\Actions\ChangeCrmRecordAction;
use FlexCrm\Modules\Crm\Application\Company\Actions\CreateCrmRecordAction;
use FlexCrm\Modules\Crm\Application\Company\Actions\ReadCrmRecordsAction;
use FlexCrm\Modules\Crm\Application\Company\Services\CrmRecordAccess;
use FlexCrm\Modules\Crm\Application\Duplicate\Services\DuplicateMatcher;
use FlexCrm\Modules\Crm\Application\Merge\Services\EntityMergeService;
use FlexCrm\Modules\Crm\Contracts\CrmProblem;
use FlexCrm\Modules\Crm\Contracts\CrmRecordRepository;
use FlexCrm\Modules\Crm\Contracts\DuplicateSearchRepository;
use FlexCrm\Modules\Crm\Contracts\DuplicateVisibility;
use FlexCrm\Modules\Crm\Contracts\EntityMergeRepository;
use FlexCrm\Modules\Crm\Contracts\IdempotencyRepository;
use FlexCrm\Modules\Crm\Contracts\MergeEventPublisher;
use FlexCrm\Modules\Crm\Contracts\RecordType;
use FlexCrm\Modules\Crm\Infrastructure\Access\CrmHttpBoundary;
use FlexCrm\Modules\Crm\Presentation\Http\Requests\CrmRecordRequest;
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
        $store = [];
        $idempotency = new class($store) implements IdempotencyRepository
        {
            /** @param array<string, array{hash: string, status: int, payload: array<string, mixed>}> $store */
            public function __construct(public array &$store) {}

            public function begin(string $companyId, string $scope, string $key, string $inputHash): ?array
            {
                $slot = $companyId.'|'.$scope.'|'.$key;
                if (!isset($this->store[$slot])) {
                    $this->store[$slot] = ['hash' => $inputHash, 'status' => 102, 'payload' => []];

                    return null;
                }
                if ($this->store[$slot]['hash'] !== $inputHash) {
                    throw new CrmProblem('idempotency_key_conflict', 409, 'Idempotency-Key reused with different payload.');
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

        $endpoint = $this->endpoint(RecordType::Company, $records, idempotency: $idempotency);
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
        self::assertSame('idempotency_key_conflict', json_decode((string) $conflict->getContent(), true)['error_code']);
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
    ): CrmRecordRequest {
        $access = $this->createStub(AccessPipelinePort::class);
        $fields = $this->createStub(FieldPolicyEnforcerPort::class);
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
            $insideTransaction = true;
            try {
                return $work();
            } finally {
                $insideTransaction = false;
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
        $recordAccess = new CrmRecordAccess($access, $this->createStub(ScopedDatabasePort::class), $records);

        return new CrmRecordRequest(
            new CreateCrmRecordAction($access, $recordAccess, $records, $quota, $idempotency),
            new ChangeCrmRecordAction($access, $recordAccess, $records, $quota, $idempotency),
            new ReadCrmRecordsAction($access, $recordAccess, $records),
            new DuplicateMatcher($access, $this->createStub(DuplicateSearchRepository::class), $this->createStub(DuplicateVisibility::class)),
            new EntityMergeService($access, $recordAccess, $this->createStub(EntityMergeRepository::class),
                $this->createStub(MergeEventPublisher::class), $quota, $idempotency),
            $fields,
        );
    }

    /** @param array<string, string> $server */
    private static function request(RecordType $type, string $body, array $server = []): Request
    {
        $request = Request::create('/api/v1/crm', 'POST', server: ['CONTENT_TYPE' => 'application/json'] + $server, content: $body);
        $request->setRouteResolver(static fn () => new class($type)
        {
            public function __construct(private RecordType $type) {}

            public function parameter(string $key): ?string
            {
                return $key === 'crmType' ? $this->type->value : null;
            }
        });

        return $request;
    }
}
