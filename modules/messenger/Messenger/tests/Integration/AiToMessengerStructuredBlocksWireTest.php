<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Tests\Integration;

use Composer\Autoload\ClassLoader;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Runtime\FileSecrets;
use FlexChassis\Runtime\Wire\MountedWireKeys;
use FlexChassis\Testing\ServiceComponentTestCase;
use FlexChassis\Wire\Client\WireClient;
use FlexChassis\Wire\Client\WireTransportInterface;
use FlexChassis\Wire\Signing\WireContext;
use FlexChassis\Wire\Signing\WireHeaderConfig;
use FlexChassis\Wire\WireOperation;
use FlexChassis\Wire\WireProtocol;
use FlexChassis\Wire\WireRequest;
use FlexChassis\Wire\WireResponse;
use FlexCrm\Modules\AgentRuntime\Application\Services\AgentRunLoopService;
use FlexCrm\Modules\AgentRuntime\Infrastructure\ChatomWireBridgeAdapter;
use FlexCrm\Modules\Messenger\Presentation\Wire\AppendStructuredBlocksWireController;
use Illuminate\Foundation\Bootstrap\HandleExceptions;
use PHPUnit\Framework\Attributes\Group;

#[Group('postgres')]
final class AiToMessengerStructuredBlocksWireTest extends ServiceComponentTestCase
{
    private const string TRACE = '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01';

    private string $keyDirectory;
    private ClassLoader $aiLoader;
    private string $accountId;
    private string $companyA;
    private string $companyB;
    private string $memberActor;
    private string $outsiderActor;
    private string $roleId;
    private string $incarnation;
    private string $resourceRef;
    private string $recoveryGeneration;
    /** @var array<string, string|false> */
    private array $savedEnv = [];

    protected function setUp(): void
    {
        parent::setUp();
        $root = dirname(__DIR__, 5);
        $this->aiLoader = new ClassLoader();
        $this->aiLoader->addPsr4('FlexCrm\\Modules\\AgentRuntime\\', $root.'/modules/ai/AgentRuntime/src');
        $this->aiLoader->register();

        $db = $this->runtimeConnection();
        $binding = $db->selectOne(
            'SELECT incarnation, resource_ref, recovery_generation FROM public.tenant_binding WHERE singleton',
        );
        self::assertNotNull($binding);
        $this->incarnation = (string) $binding->incarnation;
        $this->resourceRef = (string) $binding->resource_ref;
        $this->recoveryGeneration = (string) $binding->recovery_generation;

        $this->accountId = UuidV7::generate();
        $this->companyA = UuidV7::generate();
        $this->companyB = UuidV7::generate();
        $this->memberActor = UuidV7::generate();
        $this->outsiderActor = UuidV7::generate();
        $this->roleId = UuidV7::generate();

        $this->keyDirectory = sys_get_temp_dir().'/ai-msg-blocks-'.bin2hex(random_bytes(8));
        self::assertTrue(mkdir($this->keyDirectory, 0700));
        foreach (['ai', 'crm', 'messenger'] as $cell) {
            $ring = json_encode(['active' => 'k1', 'keys' => ['k1' => base64_encode(random_bytes(32))]], JSON_THROW_ON_ERROR);
            self::assertSame(strlen($ring), file_put_contents($this->keyDirectory.'/'.$cell.'.json', $ring));
        }

        $this->setEnv('AUDIT_ACCOUNT_ID', $this->accountId);
        $this->setEnv('AUDIT_TENANT_INCARNATION', $this->incarnation);
        $this->setEnv('AUDIT_TENANT_RESOURCE_REF', $this->resourceRef);
        $this->setEnv('AUDIT_TENANT_RECOVERY_GENERATION', $this->recoveryGeneration);
        $this->setEnv('CELL_ACCOUNT_ID', $this->accountId);
        $this->setEnv('CELL_TENANT_INCARNATION', $this->incarnation);
        $this->setEnv('CELL_TENANT_RESOURCE_REF', $this->resourceRef);
        $this->setEnv('CELL_TENANT_RECOVERY_GENERATION', $this->recoveryGeneration);
        $this->setEnv('MESSENGER_WIRE_KEY_DIR', $this->keyDirectory);
        config([
            'messenger.wire_key_directory' => $this->keyDirectory,
            'runtime.tenant_binding' => [
                'account_id' => $this->accountId,
                'incarnation' => $this->incarnation,
                'resource_ref' => $this->resourceRef,
                'recovery_generation' => $this->recoveryGeneration,
            ],
        ]);
    }

    protected function tearDown(): void
    {
        foreach ($this->savedEnv as $key => $previous) {
            if ($previous === false) {
                putenv($key);
                unset($_ENV[$key], $_SERVER[$key]);
            } else {
                putenv($key.'='.$previous);
                $_ENV[$key] = $_SERVER[$key] = $previous;
            }
        }
        if (isset($this->keyDirectory) && is_dir($this->keyDirectory)) {
            foreach (glob($this->keyDirectory.'/*.json') ?: [] as $file) {
                unlink($file);
            }
            rmdir($this->keyDirectory);
        }
        if (isset($this->aiLoader)) {
            $this->aiLoader->unregister();
        }
        HandleExceptions::flushState($this);
        parent::tearDown();
    }

    public function test_ai_run_loop_and_chatom_bridge_persist_structured_blocks_idempotently_through_http_kernel(): void
    {
        $channelId = UuidV7::generate();
        $runId = UuidV7::generate();
        $messageId = UuidV7::generate();
        $this->seedDefaultChannel($channelId, $this->companyA, $this->memberActor);

        $blocks = [
            ['type' => 'agentools.ai-citation', 'instance_id' => 'cit-1', 'data' => ['entity_id' => 'deal-42', 'excerpt' => 'Verified total']],
            ['type' => 'artifact-ref', 'instance_id' => 'art-1', 'data' => ['file_id' => 'file-99', 'title' => 'KS-2.pdf']],
        ];

        $sender = $this->sender('ai');
        $context = $this->wireContext('ai', $this->companyA, $this->memberActor);
        $wireClient = new WireClient($sender, $this->httpKernelTransport(), static fn (): array => []);
        $persistedAiAgt = [];
        $bridge = new ChatomWireBridgeAdapter(
            aiAgtBlockPersister: static function (string $acc, string $comp, string $rId, string $tId, string $mId, array $b) use (&$persistedAiAgt): array {
                $persistedAiAgt[] = ['run_id' => $rId, 'channel_id' => $tId, 'count' => count($b)];
                return [UuidV7::generate(), UuidV7::generate()];
            },
            messengerWireClient: ChatomWireBridgeAdapter::signedWireClient($wireClient, $context),
            transactionLevelProbe: fn (): int => $this->runtimeConnection()->transactionLevel(),
        );

        $verifiedRunChannels = [$runId => $channelId];
        $loop = new AgentRunLoopService(
            killSwitchReader: static fn (): array => ['tenant_killed' => false, 'run_killed' => false],
            modelTurnInvoker: static fn (): array => ['type' => 'final', 'text' => 'Summary ready.', 'ast_blocks' => $blocks],
            inProcessToolExecutor: static fn (): array => [],
            runStepPersister: static function (): void {},
            runStatusUpdater: static function (): void {},
            chatomBlockDeliverer: static fn (array $scope, string $rId, string $chId, string $mId, array $b, int $dl, int $now): array => $bridge->persistAndDeliverBlocks($scope, $rId, $chId, $mId, $b, $dl, $now),
            monotonicClockNs: static fn (): int => 1_000_000_000,
            runChannelVerifier: static fn (string $acc, string $comp, string $rId, string $chId): bool => ($verifiedRunChannels[$rId] ?? null) === $chId,
        );

        $runResult = $loop->executeRun([
            'account_id' => $this->accountId,
            'company_id' => $this->companyA,
            'actor_id' => $this->memberActor,
            'active_role_id' => $this->roleId,
            'run_id' => $runId,
            'channel_id' => $channelId,
            'message_id' => $messageId,
            'space' => 'default',
        ], 10_000_000_000);

        self::assertSame('completed', $runResult['status']);
        self::assertCount(1, $persistedAiAgt);
        $delivered = $runResult['delivered_blocks'];
        self::assertIsArray($delivered);
        self::assertSame(2, $delivered['delivered_count']);
        $firstWire = $delivered['wire_response'];
        self::assertFalse($firstWire['replayed']);
        self::assertSame($channelId, $firstWire['channel_id']);
        self::assertSame(1, $firstWire['position']);
        self::assertSame('default', $firstWire['space']);
        self::assertSame(2, $firstWire['blocks_count']);

        // Verify actual persistence in PostgreSQL 19 messenger.chatom_msg_messages
        $stored = $this->readStoredDefaultMessages($channelId, $this->companyA);
        self::assertCount(1, $stored);
        self::assertSame($firstWire['message_id'], $stored[0]->id);
        self::assertSame($this->memberActor, $stored[0]->sender_id);
        self::assertSame($delivered['wire_idempotency_key'], $stored[0]->client_message_id);
        $extra = json_decode((string) $stored[0]->extra_data, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($runId, $extra['run_id']);
        self::assertEquals($blocks, $extra['blocks']);

        // Idempotent retry through the same standard HTTP route must replay without duplicating rows
        $replay = $bridge->persistAndDeliverBlocks([
            'account_id' => $this->accountId,
            'company_id' => $this->companyA,
            'actor_id' => $this->memberActor,
            'active_role_id' => $this->roleId,
            'space' => 'default',
        ], $runId, $channelId, $messageId, $blocks, 10_000_000_000, 1_000_000_000);
        self::assertTrue($replay['wire_response']['replayed']);
        self::assertSame($firstWire['message_id'], $replay['wire_response']['message_id']);
        self::assertCount(1, $this->readStoredDefaultMessages($channelId, $this->companyA));
    }

    public function test_entity_discussions_space_persists_structured_blocks_and_unknown_space_is_rejected(): void
    {
        $entityChannelId = UuidV7::generate();
        $this->seedEntityChannel($entityChannelId, $this->companyA, $this->memberActor);
        $runId = UuidV7::generate();
        $blocks = [['type' => 'action-ref', 'instance_id' => 'act-1', 'data' => ['action' => 'approve']]];

        $ok = $this->postSigned('ai', $this->companyA, $this->memberActor, [
            'run_id' => $runId,
            'channel_id' => $entityChannelId,
            'client_message_id' => 'chatom:entity-'.bin2hex(random_bytes(8)),
            'space' => 'entity_discussions',
            'blocks' => $blocks,
        ]);
        self::assertSame(200, $ok->status);
        self::assertSame($entityChannelId, $ok->data->channel_id);
        self::assertSame('entity_discussions', $ok->data->space);

        $rows = $this->runtimeConnection()->transaction(function () use ($entityChannelId): array {
            $db = $this->runtimeConnection();
            $this->setGucs($db, $this->companyA, $this->memberActor);
            return $db->table('messenger.chatom_ent_messages')->where('channel_id', $entityChannelId)->get()->all();
        });
        self::assertCount(1, $rows);
        $extra = json_decode((string) $rows[0]->extra_data, true, flags: JSON_THROW_ON_ERROR);
        self::assertEquals($blocks, $extra['blocks']);

        $badSpace = $this->postSigned('ai', $this->companyA, $this->memberActor, [
            'run_id' => $runId,
            'channel_id' => $entityChannelId,
            'client_message_id' => 'chatom:bad-space-'.bin2hex(random_bytes(8)),
            'space' => 'arbitrary_space',
            'blocks' => $blocks,
        ]);
        self::assertSame(422, $badSpace->status);
        self::assertSame('messenger_invalid_space', $badSpace->problem->error_code);
    }

    public function test_rejects_non_member_cross_company_wrong_caller_and_unverified_run_channel_binding(): void
    {
        $channelId = UuidV7::generate();
        $runId = UuidV7::generate();
        $this->seedDefaultChannel($channelId, $this->companyA, $this->memberActor);
        $blocks = [['type' => 'agentools.ai-citation', 'instance_id' => 'c1', 'data' => ['ref' => 'x']]];

        // 1. Sender is NOT a member of the channel
        $outsider = $this->postSigned('ai', $this->companyA, $this->outsiderActor, [
            'run_id' => $runId,
            'channel_id' => $channelId,
            'client_message_id' => 'chatom:outsider-'.bin2hex(random_bytes(8)),
            'space' => 'default',
            'blocks' => $blocks,
        ]);
        self::assertSame(403, $outsider->status);
        self::assertSame('messenger_channel_access_denied', $outsider->problem->error_code);

        // 2. Member in wrong company
        $crossCompany = $this->postSigned('ai', $this->companyB, $this->memberActor, [
            'run_id' => $runId,
            'channel_id' => $channelId,
            'client_message_id' => 'chatom:companyb-'.bin2hex(random_bytes(8)),
            'space' => 'default',
            'blocks' => $blocks,
        ]);
        self::assertSame(403, $crossCompany->status);
        self::assertSame('messenger_channel_access_denied', $crossCompany->problem->error_code);

        // 3. Unverified run->channel binding (run_id === channel_id)
        $sameId = $this->postSigned('ai', $this->companyA, $this->memberActor, [
            'run_id' => $channelId,
            'channel_id' => $channelId,
            'client_message_id' => 'chatom:unverified-'.bin2hex(random_bytes(8)),
            'space' => 'default',
            'blocks' => $blocks,
        ]);
        self::assertSame(403, $sameId->status);
        self::assertSame('messenger_unverified_run_channel_binding', $sameId->problem->error_code);

        // 4. Caller cell is not 'ai'
        $wrongCaller = $this->postSigned('crm', $this->companyA, $this->memberActor, [
            'run_id' => $runId,
            'channel_id' => $channelId,
            'client_message_id' => 'chatom:crm-'.bin2hex(random_bytes(8)),
            'space' => 'default',
            'blocks' => $blocks,
        ]);
        self::assertSame(403, $wrongCaller->status);
        self::assertSame('forbidden_issuer', $wrongCaller->problem->error_code);

        // 5. Verify zero rows were persisted after all 4 denials
        self::assertCount(0, $this->readStoredDefaultMessages($channelId, $this->companyA));

        // 6. AgentRunLoopService refuses to deliver blocks when thread_id/channel_id is omitted (no silent $runId fallback)
        $loop = new AgentRunLoopService(
            killSwitchReader: static fn (): array => ['tenant_killed' => false, 'run_killed' => false],
            modelTurnInvoker: static fn (): array => ['type' => 'final', 'text' => 'hi', 'ast_blocks' => $blocks],
            inProcessToolExecutor: static fn (): array => [],
            runStepPersister: static function (): void {},
            runStatusUpdater: static function (): void {},
            chatomBlockDeliverer: static function (): array {
                self::fail('Unverified channel binding must never reach Chatom block deliverer.');
            },
            monotonicClockNs: static fn (): int => 1_000_000_000,
        );
        try {
            (void) $loop->executeRun([
                'account_id' => $this->accountId,
                'company_id' => $this->companyA,
                'run_id' => $runId,
            ], 10_000_000_000);
            self::fail('Expected DomainProblem for missing run->channel binding.');
        } catch (\FlexChassis\Kernel\Problem\DomainProblem $problem) {
            self::assertSame('ai.unverified_run_channel_binding', $problem->errorCode);
        }
    }

    private function seedDefaultChannel(string $channelId, string $companyId, string $actorId): void
    {
        $this->runtimeConnection()->transaction(function () use ($channelId, $companyId, $actorId): void {
            $db = $this->runtimeConnection();
            $this->setGucs($db, $companyId, $actorId);
            $now = now();
            $db->table('messenger.chatom_msg_channels')->insert([
                'id' => $channelId, 'type' => 'team_private', 'title' => 'AI Channel',
                'created_by_type' => 'user', 'created_by_id' => $actorId,
                'member_count' => 1, 'frozen' => false, 'created_at' => $now, 'updated_at' => $now,
            ]);
            $db->table('messenger.chatom_msg_members')->insert([
                'id' => UuidV7::generate(), 'channel_id' => $channelId,
                'actor_type' => 'user', 'actor_id' => $actorId,
                'channel_role' => 'owner', 'joined_at' => $now, 'created_at' => $now, 'updated_at' => $now,
            ]);
            $db->table('messenger.msg_channel_scopes')->insert([
                'chatom_channel_id' => $channelId, 'company_id' => $companyId,
                'visibility_scope' => 'company_private', 'channel_kind' => 'team_private',
                'is_cross_company' => false, 'is_frozen' => false, 'created_by' => $actorId,
            ]);
        });
    }

    private function seedEntityChannel(string $channelId, string $companyId, string $actorId): void
    {
        $this->runtimeConnection()->transaction(function () use ($channelId, $companyId, $actorId): void {
            $db = $this->runtimeConnection();
            $this->setGucs($db, $companyId, $actorId);
            $now = now();
            $db->table('messenger.chatom_ent_channels')->insert([
                'id' => $channelId, 'type' => 'entity_bound',
                'created_by_type' => 'user', 'created_by_id' => $actorId,
                'frozen' => false, 'created_at' => $now, 'updated_at' => $now,
            ]);
        });
    }

    /** @return list<object> */
    private function readStoredDefaultMessages(string $channelId, string $companyId): array
    {
        return $this->runtimeConnection()->transaction(function () use ($channelId, $companyId): array {
            $db = $this->runtimeConnection();
            $this->setGucs($db, $companyId, $this->memberActor);
            return $db->table('messenger.chatom_msg_messages')->where('channel_id', $channelId)->orderBy('position')->get()->all();
        });
    }

    private function setGucs(\Illuminate\Database\Connection $db, string $companyId, string $actorId): void
    {
        $db->selectOne(
            "SELECT set_config('flexcrm.account_id', ?, true), set_config('flexcrm.company_id', ?, true), set_config('flexcrm.visible_company_ids', ?, true), set_config('flexcrm.actor_id', ?, true), set_config('flexcrm.active_role_id', ?, true), set_config('flexcrm.company_mode', 'scoped', true)",
            [$this->accountId, $companyId, '{'.$companyId.'}', $actorId, $this->roleId],
            false,
        );
    }

    private function sender(string $issuer): WireProtocol
    {
        return new WireProtocol(
            new WireHeaderConfig('FlexCrm', $issuer, ['central', 'crm', 'files', 'messenger', 'feed', 'ai'], 'central', 'Context-Sig', 'company_id', 'company_mode'),
            new MountedWireKeys(new FileSecrets($this->keyDirectory)),
        );
    }

    private function wireContext(string $issuer, string $companyId, string $actorId): WireContext
    {
        return WireContext::fromClaims([
            'account_id' => $this->accountId,
            'incarnation' => $this->incarnation,
            'company_id' => $companyId,
            'company_mode' => 'scoped',
            'actor_id' => $actorId,
            'active_role_id' => $this->roleId,
            'active_role_slug' => 'company_owner',
            'role_revision' => 1,
            'policy_epoch' => 1,
            'access_epoch' => 1,
            'org_epoch' => 1,
            'issuer_cell' => $issuer,
            'audience_cell' => 'messenger',
            'issued_at_unix_ms' => time() * 1000,
            'nonce' => bin2hex(random_bytes(16)),
            'hop_count' => 0,
        ], $this->sender($issuer)->headers);
    }

    private function httpKernelTransport(): WireTransportInterface
    {
        $test = $this;
        return new readonly class($test) implements WireTransportInterface {
            public function __construct(private AiToMessengerStructuredBlocksWireTest $test) {}

            public function send(WireRequest $request, string $audienceCell, int $timeoutMs): WireResponse
            {
                return $this->test->dispatchWireThroughHttpKernel($request);
            }
        };
    }

    public function dispatchWireThroughHttpKernel(WireRequest $request): WireResponse
    {
        $response = $this->call(
            $request->method,
            $request->path,
            server: $this->transformHeadersToServerVars($request->headers),
            content: $request->body,
        );

        return new WireResponse($response->getStatusCode(), $response->headers->all(), (string) $response->getContent());
    }

    /** @param array<string, mixed> $payload */
    private function postSigned(string $issuer, string $companyId, string $actorId, array $payload): \FlexChassis\Wire\WireResult
    {
        $sender = $this->sender($issuer);
        $op = new WireOperation(AppendStructuredBlocksWireController::OPERATION, 'POST', AppendStructuredBlocksWireController::PATH, mutation: true);
        $req = $sender->request(
            $op,
            $this->wireContext($issuer, $companyId, $actorId),
            UuidV7::generate(),
            (string) ($payload['client_message_id'] ?? UuidV7::generate()),
            json_encode($payload, JSON_THROW_ON_ERROR),
            10_000,
            self::TRACE,
        );

        return $sender->verifyResponse($req, 'messenger', $this->dispatchWireThroughHttpKernel($req))->result;
    }

    private function setEnv(string $key, string $value): void
    {
        if (!array_key_exists($key, $this->savedEnv)) {
            $this->savedEnv[$key] = getenv($key);
        }
        putenv($key.'='.$value);
        $_ENV[$key] = $_SERVER[$key] = $value;
    }
}
