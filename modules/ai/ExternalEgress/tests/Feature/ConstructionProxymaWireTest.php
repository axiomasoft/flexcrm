<?php

declare(strict_types=1);

namespace FlexCrm\Modules\ExternalEgress\Tests\Feature;

use Composer\Autoload\ClassLoader;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Wire\Client\WireTransportInterface;
use FlexChassis\Wire\Server\WireCall;
use FlexChassis\Wire\Signing\WireContext;
use FlexChassis\Wire\{WireOperation, WireOutcome, WireProtocol, WireRequest, WireResponse};
use FlexCrm\Modules\Access\Contracts\{AccessPipeline, PreparedAuthorization, ResolvedFieldPolicy};
use FlexCrm\Modules\ExternalEgress\Contracts\{GovernedEgress, SubmissionReconciler, UkepSignatureVerifier};
use FlexCrm\Modules\ExternalEgress\Infrastructure\ExternalEgressServiceProvider;
use FlexCrm\Modules\Organization\Infrastructure\OrgStructureBindings;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Sdk\ValueObjects\UuidV7 as SdkUuidV7;
use FlexCrm\Verticals\Construction\Application\Actions\{SubmitExternalPackageAction, SubmitExternalPackageInput};
use FlexCrm\Verticals\Construction\Application\SubmitExternalPackageHandler;
use FlexCrm\Verticals\Construction\Infrastructure\ConstructionServiceProvider;
use FlexCrm\Verticals\Construction\Infrastructure\Egress\AiGatewayProxymaClient;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Database\{Connection, DatabaseManager};
use Illuminate\Database\Query\Builder;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Redis\Connections\PhpRedisConnection;
use Illuminate\Redis\RedisManager;
use Illuminate\Routing\Router;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

final class ConstructionProxymaWireTest extends TestCase
{
    private Container $previousContainer;
    private ClassLoader $crmLoader;
    private string $keyDirectory;
    private Application $ai;
    private WireProtocol $sender;
    private WireContext $context;
    private DatabaseManager $database;
    private RoutedConstructionWireTransport $transport;
    private AiGatewayProxymaClient $client;

    protected function setUp(): void
    {
        parent::setUp();
        $root = dirname(__DIR__, 5);
        $this->previousContainer = Container::getInstance();
        $this->crmLoader = new ClassLoader();
        foreach ([
            'FlexCrm\\Verticals\\Construction\\' => 'modules/verticals/Construction/src',
            'FlexCrm\\Modules\\Access\\' => 'modules/crm/Access/src',
            'FlexCrm\\Modules\\Organization\\' => 'modules/crm/Organization/src',
            'FlexCrm\\Modules\\VerticalHost\\' => 'modules/crm/VerticalHost/src',
        ] as $namespace => $directory) {
            $this->crmLoader->addPsr4($namespace, $root.'/'.$directory);
        }
        $this->crmLoader->register();
        $this->keyDirectory = sys_get_temp_dir().'/construction-proxyma-'.bin2hex(random_bytes(6));
        mkdir($this->keyDirectory, 0700);
        foreach (['crm', 'ai'] as $cell) {
            file_put_contents($this->keyDirectory.'/'.$cell.'.json', json_encode([
                'active' => 'test', 'keys' => ['test' => base64_encode(random_bytes(32))],
            ], JSON_THROW_ON_ERROR));
        }

        $crm = new Application($root.'/apps/crm');
        $crm->instance('config', new Repository(['org_structure' => ['wire_key_directory' => $this->keyDirectory]]));
        OrgStructureBindings::register($crm);
        $this->sender = $crm->make(WireProtocol::class);
        $this->context = WireContext::fromClaims([
            'account_id' => UuidV7::generate(), 'incarnation' => 'fixture', 'scope_id' => UuidV7::generate(), 'scope_mode' => 'scoped',
            'actor_id' => UuidV7::generate(), 'active_role_id' => UuidV7::generate(), 'active_role_slug' => 'engineer',
            'role_revision' => 1, 'policy_epoch' => 1, 'access_epoch' => 1, 'org_epoch' => 1,
            'issuer_cell' => 'crm', 'audience_cell' => 'ai', 'issued_at_unix_ms' => (int) floor(microtime(true) * 1000),
            'nonce' => bin2hex(random_bytes(16)), 'hop_count' => 0,
        ], $this->sender->headers);
        $this->database = $this->createStub(DatabaseManager::class);
        $this->database->method('getConnections')->willReturn([]);

        $this->ai = new Application($root.'/apps/ai');
        $this->ai->instance('files', new Filesystem());
        $config = new Repository(['proxyma' => require $root.'/apps/ai/config/proxyma.php', 'packman' => ['schema' => ['auto_load_migrations' => false]]]);
        $config->set('proxyma.policy.project_defaults.tenant_account_id', $this->context->accountId);
        $config->set('proxyma.policy.project_defaults.tenant_incarnation', $this->context->incarnation);
        $config->set('proxyma.policy.project_defaults.wire_key_directory', $this->keyDirectory);
        $this->ai->instance('config', $config);
        $provider = new ExternalEgressServiceProvider($this->ai);
        $provider->register();
        $this->ai->instance(DatabaseManager::class, $this->database);
        $this->ai->instance(SubmissionReconciler::class, $this->createStub(SubmissionReconciler::class));
        $router = $this->ai->make('router');
        $provider->boot($router);

        $this->transport = new RoutedConstructionWireTransport($this->ai, $router);
        $this->client = new AiGatewayProxymaClient($this->sender, new JcsCanonicalizer(), $this->database, $this->transport);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->keyDirectory.'/*.json') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->keyDirectory);
        $this->crmLoader->unregister();
        Container::setInstance($this->previousContainer);
        parent::tearDown();
    }

    public function testSignedExecuteReachesTheAuthorizedEgressBoundaryForTheExactCompany(): void
    {
        $id = UuidV7::generate();
        $permit = UuidV7::generate();
        $key = 'at1:'.hash('sha256', 'approved submission');
        $payload = 'approved package';
        $signature = 'detached signature';
        $thumbprint = hash('sha256', 'signer');
        $verification = $this->createMock(UkepSignatureVerifier::class);
        $verification->expects(self::once())->method('verify')->with($payload, $signature, hash('sha256', $payload))->willReturn($thumbprint);
        $egress = $this->createMock(GovernedEgress::class);
        $egress->expects(self::once())->method('send')->with(self::callback(function (WireCall $call) use ($id, $key): bool {
            self::assertSame($this->context->scopeId, $call->context->scopeId);
            self::assertSame($this->context->actorId, $call->context->actorId);
            self::assertSame($id, $call->operationId);
            self::assertSame($key, $call->idempotencyKey);
            return $call->operation->name === 'ai.proxyma.execute_submission';
        }), $permit, $payload, $signature, $thumbprint)->willReturn(['status' => 'sent']);
        $this->ai->instance(UkepSignatureVerifier::class, $verification);
        $this->ai->instance(GovernedEgress::class, $egress);
        $nonce = $this->createMock(PhpRedisConnection::class);
        $nonce->expects(self::once())->method('set')->with(self::stringStartsWith('proxyma:construction:nonce:'), '1', 'EX', 310, 'NX')->willReturn(true);
        $this->useNonceConnection($nonce);

        self::assertSame('sent', $this->client->execute($this->context, $id, $key, $permit, $payload, $signature));
    }

    public function testAiReturnsASignedDenialForACrmHoldingScopeBeforeUsingRedisOrEgress(): void
    {
        $redis = $this->createMock(RedisManager::class);
        $redis->expects(self::never())->method('connection');
        $this->ai->instance(RedisManager::class, $redis);
        $verifier = $this->createMock(UkepSignatureVerifier::class);
        $verifier->expects(self::never())->method('verify');
        $this->ai->instance(UkepSignatureVerifier::class, $verifier);
        $this->ai->instance(GovernedEgress::class, $this->createStub(GovernedEgress::class));
        $context = WireContext::fromClaims(array_replace($this->context->claims(), ['scope_mode' => 'holding_all']), $this->sender->headers);
        $operation = new WireOperation('ai.proxyma.verify_submission', 'POST', '/internal/v1/proxyma/verify-submission', mutation: false);
        $request = $this->sender->request($operation, $context, UuidV7::generate(), null, '{}', 2000, '00-'.bin2hex(random_bytes(16)).'-'.bin2hex(random_bytes(8)).'-01');
        $receipt = $this->sender->verifyResponse($request, 'ai', $this->transport->send($request, 'ai', 2000));
        self::assertSame(WireOutcome::NotApplied, $receipt->result->outcome);
        self::assertSame(403, $receipt->result->status);
        self::assertSame('forbidden_issuer', $receipt->result->problem->error_code);
    }

    public function testSignedSignatureVerificationConsumesTheNonceOnce(): void
    {
        $digest = hash('sha256', 'package');
        $thumbprint = hash('sha256', 'signer');
        $verification = $this->createMock(UkepSignatureVerifier::class);
        $verification->expects(self::once())->method('verify')->with('package', 'signature', $digest)->willReturn($thumbprint);
        $this->ai->instance(UkepSignatureVerifier::class, $verification);
        $this->ai->instance(GovernedEgress::class, $this->createStub(GovernedEgress::class));
        $nonce = $this->createMock(PhpRedisConnection::class);
        $claimed = null;
        $nonce->expects(self::exactly(2))->method('set')->with(self::stringStartsWith('proxyma:construction:nonce:'), '1', 'EX', 310, 'NX')
            ->willReturnCallback(static function (string $key) use (&$claimed): bool {
                if ($claimed === null) {
                    $claimed = $key;
                    return true;
                }
                self::assertSame($claimed, $key);
                return false;
            });
        $this->useNonceConnection($nonce);
        self::assertSame($thumbprint, $this->client->verify($this->context, UuidV7::generate(), 'package', 'signature'));
        $request = $this->transport->lastRequest;
        self::assertNotNull($request);
        $repeat = $this->sender->verifyResponse($request, 'ai', $this->transport->send($request, 'ai', 2000));
        self::assertSame(WireOutcome::NotApplied, $repeat->result->outcome);
        self::assertSame(409, $repeat->result->status);
        self::assertSame('wire_replay_detected', $repeat->result->problem?->error_code);
    }

    public function testReconcileUsesTheOriginalKeyAndSignsARefusalWhenItIsMissing(): void
    {
        $id = UuidV7::generate();
        $permit = UuidV7::generate();
        $key = 'at1:'.hash('sha256', 'approved submission');
        $reconciler = $this->createMock(SubmissionReconciler::class);
        $reconciler->expects(self::once())->method('reconcile')->with(self::callback(
            static fn (WireCall $call): bool => $call->idempotencyKey === $key && $call->operationId === $id,
        ), $permit)->willReturn('reconciled_confirmed');
        $this->ai->instance(SubmissionReconciler::class, $reconciler);
        $this->ai->instance(GovernedEgress::class, $this->createStub(GovernedEgress::class));
        $this->ai->instance(UkepSignatureVerifier::class, $this->createStub(UkepSignatureVerifier::class));
        $nonce = $this->createMock(PhpRedisConnection::class);
        $nonce->expects(self::once())->method('set')->willReturn(true);
        $this->useNonceConnection($nonce);
        self::assertSame('reconciled_confirmed', $this->client->reconcile($this->context, $id, $key, $permit));

        $operation = new WireOperation('ai.proxyma.reconcile_submission', 'POST', '/internal/v1/proxyma/reconcile-submission', mutation: false);
        $request = $this->sender->request($operation, $this->context, $id, null, json_encode(['permit_id' => $permit], JSON_THROW_ON_ERROR),
            2000, '00-'.bin2hex(random_bytes(16)).'-'.bin2hex(random_bytes(8)).'-01');
        $refusal = $this->sender->verifyResponse($request, 'ai', $this->transport->send($request, 'ai', 2000));
        self::assertSame(WireOutcome::NotApplied, $refusal->result->outcome);
        self::assertSame(400, $refusal->result->status);
        self::assertSame('invalid_idempotency_key', $refusal->result->problem?->error_code);
    }

    public function testCrmDeniesARequestForAnotherCompanyBeforeEnteringTheSubmissionTransaction(): void
    {
        $foreign = WireContext::fromClaims(array_replace($this->context->claims(), ['scope_id' => UuidV7::generate()]), $this->sender->headers);
        $submissionId = UuidV7::generate();
        $authorization = new PreparedAuthorization(
            $this->createStub(Connection::class), $this->context->accountId, $this->context->scopeId, $this->context->actorId,
            'user', $this->context->actorId, $this->context->activeRoleId, $this->context->activeRoleSlug,
            UuidV7::generate(), UuidV7::generate(), 1, 1, 1, 1, 1, 1, 'cns.external.submit', ResolvedFieldPolicy::fromRules([]),
            dataScope: 'company', companyScopeIds: [$this->context->scopeId], mutation: true,
        );
        $access = $this->createMock(AccessPipeline::class);
        $access->expects(self::once())->method('prepare')->with(
            'cns.external.submit',
            [],
            'vert.construction.external_submit',
            ['submission_id' => $submissionId],
            [],
            [
                'entity_type' => 'vert_construction.cns_external_submissions',
                'entity_id' => $submissionId,
                'company_id' => $foreign->scopeId,
            ],
        )->willReturn($authorization);
        $access->expects(self::never())->method('execute');
        $this->expectException(AuthorizationException::class);
        (new SubmitExternalPackageHandler($access, $this->client))->prepare($foreign, $submissionId, 'blob', 'package', 'signature');
    }

    public function testMcpSubmitPackageActionAuthorizesSpecificUkepPackageAndReachesGovernedEgress(): void
    {
        $root = dirname(__DIR__, 5);
        $ks2ActId = UuidV7::generate();
        $submissionId = UuidV7::generate();
        $blobRef = UuidV7::generate();
        $permitId = UuidV7::generate();
        $idempotencyKey = 'at1:'.hash('sha256', 'mcp-approved-ks2-package');
        $payload = '<Fns691Package act="'.$ks2ActId.'"/>';
        $signature = 'CMS-DETACHED-UKEP-SIGNATURE-BYTES';
        $payloadDigest = hash('sha256', $payload);
        $signatureDigest = hash('sha256', $signature);
        $thumbprint = hash('sha256', 'qualified-cert-thumbprint');

        $state = (object) [
            'id' => $submissionId,
            'company_id' => $this->context->scopeId,
            'provider_code' => 'diadoc',
            'idempotency_key' => $idempotencyKey,
            'payload_sha256' => $payloadDigest,
            'signature_blob_ref' => $blobRef,
            'pxm_permit_id' => null,
            'pxm_operation_id' => null,
            'pxm_endpoint_key' => null,
            'status' => 'draft',
        ];

        $txLevel = 0;
        $connection = $this->createMock(Connection::class);
        $connection->method('transactionLevel')->willReturnCallback(static function () use (&$txLevel): int {
            return $txLevel;
        });
        $connection->method('getRawPdo')->willReturn(null);
        $connection->method('scalar')->willReturnCallback(
            static function (string $sql, array $bindings) use ($signatureDigest, $permitId, $submissionId, $idempotencyKey, $payloadDigest): string {
                if (str_contains($sql, 'flexcrm.construction_signature_sha256')) {
                    TestCase::assertSame([$signatureDigest], $bindings);
                    return $signatureDigest;
                }
                if (str_contains($sql, 'ai_pxm.claim_send_locked_v1')) {
                    TestCase::assertSame(['diadoc', 'diadoc', $submissionId, $idempotencyKey, $payloadDigest, 30000], $bindings);
                    return $permitId;
                }
                throw new \RuntimeException('Unexpected scalar query: '.$sql);
            },
        );
        $connection->method('table')->willReturnCallback(function (string $table) use ($state, $submissionId): Builder {
            self::assertSame('vert_construction.cns_external_submissions', $table);
            $builder = $this->createMock(Builder::class);
            $builder->method('where')->willReturnCallback(function (string $col, mixed $val) use ($builder, $state, $submissionId): Builder {
                if ($col === 'company_id') {
                    self::assertSame($this->context->scopeId, $val);
                } elseif ($col === 'id') {
                    self::assertSame($submissionId, $val);
                }
                return $builder;
            });
            $builder->method('lock')->with('FOR UPDATE NOWAIT')->willReturn($builder);
            $builder->method('first')->willReturnCallback(static fn (): object => clone $state);
            $builder->method('update')->willReturnCallback(static function (array $values) use ($state): int {
                foreach ($values as $k => $v) {
                    $state->{$k} = $v;
                }
                return 1;
            });
            return $builder;
        });

        $authorization = new PreparedAuthorization(
            $connection, $this->context->accountId, $this->context->scopeId, $this->context->actorId,
            'user', $this->context->actorId, $this->context->activeRoleId, $this->context->activeRoleSlug,
            UuidV7::generate(), UuidV7::generate(), 1, 1, 1, 1, 1, 1, 'cns.external.submit', ResolvedFieldPolicy::fromRules([]),
            dataScope: 'company', companyScopeIds: [$this->context->scopeId], mutation: true,
        );
        $access = $this->createMock(AccessPipeline::class);
        $access->expects(self::exactly(4))->method('prepare')->with(
            'cns.external.submit',
            [],
            'vert.construction.external_submit',
            ['submission_id' => $submissionId],
            [],
            [
                'entity_type' => 'vert_construction.cns_external_submissions',
                'entity_id' => $submissionId,
                'company_id' => $this->context->scopeId,
            ],
        )->willReturn($authorization);
        $access->expects(self::exactly(4))->method('execute')->willReturnCallback(
            static function (PreparedAuthorization $auth, \Closure $work) use ($connection, &$txLevel): mixed {
                $txLevel = 1;
                try {
                    return $work($connection);
                } finally {
                    $txLevel = 0;
                }
            },
        );

        // AI side: UkepSignatureVerifier invoked on both verify-submission and execute-submission, then GovernedEgress::send()
        $verifier = $this->createMock(UkepSignatureVerifier::class);
        $verifier->expects(self::exactly(2))->method('verify')->with($payload, $signature, $payloadDigest)->willReturn($thumbprint);
        $egress = $this->createMock(GovernedEgress::class);
        $egress->expects(self::once())->method('send')->with(self::callback(function (WireCall $call) use ($submissionId, $idempotencyKey): bool {
            self::assertSame($this->context->accountId, $call->context->accountId);
            self::assertSame($this->context->scopeId, $call->context->scopeId);
            self::assertSame($submissionId, $call->operationId);
            self::assertSame($idempotencyKey, $call->idempotencyKey);
            return $call->operation->name === 'ai.proxyma.execute_submission';
        }), $permitId, $payload, $signature, $thumbprint)->willReturn(['status' => 'sent']);
        $this->ai->instance(UkepSignatureVerifier::class, $verifier);
        $this->ai->instance(GovernedEgress::class, $egress);
        $nonce = $this->createMock(PhpRedisConnection::class);
        $nonce->expects(self::exactly(2))->method('set')->with(self::stringStartsWith('proxyma:construction:nonce:'), '1', 'EX', 310, 'NX')->willReturn(true);
        $this->useNonceConnection($nonce);

        // Wire CRM ConstructionServiceProvider and resolve the MCP action SubmitExternalPackageAction
        $crm = new Application($root.'/apps/crm');
        $crm->instance('config', new Repository([
            'org_structure' => ['wire_key_directory' => $this->keyDirectory],
            'verticals' => ['ai_wire_origin' => 'http://ai.internal', 'manifests' => [['slug' => 'construction']]],
        ]));
        (new ConstructionServiceProvider($crm))->register();
        $crm->instance(AccessPipeline::class, $access);
        $crm->instance(AiGatewayProxymaClient::class, $this->client);
        $crm->instance('construction.signed_package_loader', fn (string $acc, string $comp, string $act, string $recipient, OperationContext $ctx): array => [
            'wire_context' => $this->context,
            'submission_id' => $submissionId,
            'blob_ref' => $blobRef,
            'payload' => $payload,
            'signature' => $signature,
            'already_queued' => false,
        ]);

        $action = $crm->make(SubmitExternalPackageAction::class);
        Container::setInstance($this->ai);
        $opCtx = new OperationContext(
            accountId: SdkUuidV7::fromString($this->context->accountId),
            activeCompanyId: SdkUuidV7::fromString($this->context->scopeId),
            companyMode: 'scoped',
            visibleCompanyIds: [$this->context->scopeId],
            actorUserId: SdkUuidV7::fromString($this->context->actorId),
            activeRoleId: SdkUuidV7::fromString($this->context->activeRoleId),
            orgScopeLtree: null,
            licensedAppSlots: ['app:construction_external'],
            policyEpoch: 1,
            operationId: SdkUuidV7::fromString(UuidV7::generate()),
            idempotencyKey: $idempotencyKey,
            traceparent: '00-'.bin2hex(random_bytes(16)).'-'.bin2hex(random_bytes(8)).'-01',
            deadlineMonotonicNs: (int) hrtime(true) + 5_000_000_000,
            channel: 'mcp',
        );

        $output = $action->execute(new SubmitExternalPackageInput($ks2ActId, 'diadoc-participant-01'), $opCtx);
        self::assertSame($submissionId, $output->submissionId);
        self::assertSame($ks2ActId, $output->ks2ActId);
        self::assertSame('sent', $output->dispatchStatus);
        self::assertSame('sent', $state->status);
        self::assertSame($permitId, $state->pxm_permit_id);

        // Negative 1: MCP action refuses non-scoped companyMode (holding_all) before touching handler or AI
        $holdingCtx = new OperationContext(
            accountId: SdkUuidV7::fromString($this->context->accountId),
            activeCompanyId: SdkUuidV7::fromString($this->context->scopeId),
            companyMode: 'holding_all',
            visibleCompanyIds: [$this->context->scopeId],
            actorUserId: SdkUuidV7::fromString($this->context->actorId),
            activeRoleId: SdkUuidV7::fromString($this->context->activeRoleId),
            orgScopeLtree: null,
            licensedAppSlots: ['app:construction_external'],
            policyEpoch: 1,
            operationId: SdkUuidV7::fromString(UuidV7::generate()),
            idempotencyKey: $idempotencyKey,
            traceparent: '00-'.bin2hex(random_bytes(16)).'-'.bin2hex(random_bytes(8)).'-01',
            deadlineMonotonicNs: (int) hrtime(true) + 5_000_000_000,
            channel: 'mcp',
        );
        try {
            (void) $action->execute(new SubmitExternalPackageInput($ks2ActId, 'diadoc-participant-01'), $holdingCtx);
            self::fail('Expected holding_all MCP dispatch to fail closed.');
        } catch (DomainProblem $problem) {
            self::assertSame('construction.scoped_company_required', $problem->errorCode);
        }

        // Negative 2: Missing UKЭП signature fails closed before entering DB transaction or calling AI
        $crm->instance('construction.signed_package_loader', fn (): array => [
            'wire_context' => $this->context,
            'submission_id' => $submissionId,
            'blob_ref' => $blobRef,
            'payload' => $payload,
            'signature' => '',
            'already_queued' => false,
        ]);
        $unsignedAction = $crm->make(SubmitExternalPackageAction::class);
        $this->expectException(ConflictHttpException::class);
        (void) $unsignedAction->execute(new SubmitExternalPackageInput($ks2ActId, 'diadoc-participant-01'), $opCtx);
    }

    private function useNonceConnection(PhpRedisConnection $nonce): void
    {
        $redis = $this->createStub(RedisManager::class);
        $redis->method('connection')->willReturn($nonce);
        $this->ai->instance(RedisManager::class, $redis);
    }
}

final class RoutedConstructionWireTransport implements WireTransportInterface
{
    public ?WireRequest $lastRequest = null;

    public function __construct(private readonly Application $app, private readonly Router $router) {}

    public function send(WireRequest $request, string $audienceCell, int $timeoutMs): WireResponse
    {
        $this->lastRequest = $request;
        TestCase::assertSame('ai', $audienceCell);
        TestCase::assertNotNull($request->header('FlexCrm-Context-Sig'));
        $http = Request::create($request->path, $request->method, content: $request->body);
        $http->headers->add($request->headers);
        $this->app->instance('request', $http);
        $response = $this->router->dispatch($http);
        return new WireResponse($response->getStatusCode(), $response->headers->all(), (string) $response->getContent());
    }
}
