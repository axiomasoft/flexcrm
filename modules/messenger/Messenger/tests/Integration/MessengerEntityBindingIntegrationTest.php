<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Tests\Integration;

use Closure;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Runtime\ConnectionHygiene;
use FlexChassis\Wire\Client\WireTransportInterface;
use FlexChassis\Wire\Signing\KeyRingInterface;
use FlexChassis\Wire\Signing\WireHeaderConfig;
use FlexChassis\Wire\Signing\WireKey;
use FlexChassis\Wire\WireProtocol;
use FlexChassis\Wire\WireRequest;
use FlexChassis\Wire\WireResponse;
use FlexCrm\Modules\Messenger\Application\Actions\EntityDiscussions\EnsureEntityChannelHandler;
use FlexCrm\Modules\Messenger\Application\Ports\EntityDiscussions\EntityAclAuthority;
use FlexCrm\Modules\Messenger\Application\Ports\EntityDiscussions\EntityAclCache;
use FlexCrm\Modules\Messenger\Application\Ports\EntityDiscussions\EntityAuthorityResolver;
use FlexCrm\Modules\Messenger\Application\Ports\EntityDiscussions\EntityCapabilityVerifier;
use FlexCrm\Modules\Messenger\Application\Ports\EntityDiscussions\EntityChannelRepository;
use FlexCrm\Modules\Messenger\Application\Ports\EntityDiscussions\EntityDiscussionEvents;
use FlexCrm\Modules\Messenger\Application\Ports\EntityDiscussions\EntitySubscriptions;
use FlexCrm\Modules\Messenger\Application\Ports\EntityDiscussions\MentionFanOutQueue;
use FlexCrm\Modules\Messenger\Application\Ports\MessengerTransaction;
use FlexCrm\Modules\Messenger\Application\Ports\SpaceChatGateway;
use FlexCrm\Modules\Messenger\Application\Services\EntityDiscussionSyncService;
use FlexCrm\Modules\Messenger\Application\Services\EntityDiscussions\CrmEntityChannelPolicy;
use FlexCrm\Modules\Messenger\Application\Services\EntityDiscussions\EntityDiscussionMessages;
use FlexCrm\Modules\Messenger\Domain\Entities\DiscussionBindingState;
use FlexCrm\Modules\Messenger\Domain\EntityDiscussions\EntityChannel;
use FlexCrm\Modules\Messenger\Domain\EntityDiscussions\EntityReference;
use FlexCrm\Modules\Messenger\Domain\MessengerAccess;
use FlexCrm\Modules\Messenger\Infrastructure\Wire\WireEntityAuthorityClient;
use FlexCrm\Modules\Messenger\Tests\Support\AccessFixture as Fixture;
use Generator;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use FlexCrm\Modules\Messenger\Infrastructure\Repositories\ResolveDiscussionRepository;
use PHPUnit\Framework\TestCase;
use RuntimeException;

require_once dirname(__DIR__).'/Support/AccessFixture.php';

final class MessengerEntityBindingIntegrationTest extends TestCase
{
    private const string SOURCE_DEAL = '00000000-0000-7000-8000-0000000000d1';

    private const string TARGET_DEAL = '00000000-0000-7000-8000-0000000000d2';

    private const string SOURCE_CHANNEL = '00000000-0000-7000-8000-0000000000c1';

    private const string TARGET_CHANNEL = '00000000-0000-7000-8000-0000000000c2';

    /** @var array<string, EntityChannel> keyed by EntityReference::key() */
    private array $channels = [];

    /** @var array<string, list<array{id: string, body: string}>> keyed by chat channel id */
    private array $messages = [];

    /** @var array<string, array{visible: bool, allowed_actions: list<string>, acl_version: ?int, lifecycle_state: ?string}> */
    private array $decisions = [];

    public function test_entity_merged_sets_read_only_merged_without_history_leak(): void
    {
        $source = new EntityReference('deal', self::SOURCE_DEAL);
        $target = new EntityReference('deal', self::TARGET_DEAL);
        $this->channels[$source->key()] = new EntityChannel(self::SOURCE_CHANNEL, 3, 'active', 2);
        $this->channels[$target->key()] = new EntityChannel(self::TARGET_CHANNEL, 7, 'active', 1);
        $this->messages[self::SOURCE_CHANNEL] = [['id' => 'm-1', 'body' => 'source secret pricing'], ['id' => 'm-2', 'body' => 'source follow-up']];
        $this->messages[self::TARGET_CHANNEL] = [['id' => 'm-9', 'body' => 'target only']];
        $access = Fixture::access();
        $sync = $this->sync();

        // 1. core.entity.merged.v1 flips the source channel to read_only_merged.
        $states = $sync->consume(EntityDiscussionSyncService::EVENT_MERGED, [
            'company_id' => Fixture::COMPANY_A,
            'entity_type' => 'sales.deal',
            'entity_id' => self::SOURCE_DEAL,
            'merged_into' => ['type' => 'sales.deal', 'id' => self::TARGET_DEAL],
        ], $access->scope);
        self::assertSame(['channel_mode' => 'read_only_merged'], $states);

        $merged = $this->channels[$source->key()];
        self::assertTrue($merged->isReadOnlyMerged());
        self::assertSame(['type' => 'sales.deal', 'id' => self::TARGET_DEAL], $merged->mergedInto());
        self::assertSame(self::SOURCE_CHANNEL, $merged->channelId, 'The source keeps its own chat channel.');

        // 2. No history transfer: both channels keep exactly their own messages.
        self::assertSame(['m-1', 'm-2'], array_column($this->messages[self::SOURCE_CHANNEL], 'id'));
        self::assertSame(['m-9'], array_column($this->messages[self::TARGET_CHANNEL], 'id'));
        self::assertFalse($this->channels[$target->key()]->isReadOnlyMerged());

        // Idempotent replay; a different merge target is a conflict.
        self::assertNotNull($sync->onEntityMerged($access->scope, [
            'company_id' => Fixture::COMPANY_A, 'entity_type' => 'sales.deal', 'entity_id' => self::SOURCE_DEAL,
            'merged_into' => ['type' => 'sales.deal', 'id' => self::TARGET_DEAL],
        ]));
        try {
            $sync->onEntityMerged($access->scope, [
                'company_id' => Fixture::COMPANY_A, 'entity_type' => 'sales.deal', 'entity_id' => self::SOURCE_DEAL,
                'merged_into' => ['type' => 'sales.deal', 'id' => '00000000-0000-7000-8000-0000000000d3'],
            ]);
            self::fail('A merged channel cannot be re-merged into another entity.');
        } catch (DomainProblem $problem) {
            self::assertSame('messenger.channel_already_merged', $problem->errorCode);
        }

        // 3. Posting into the merged source channel is blocked (and nothing reaches the chat gateway).
        $chat = $this->chat(expectSends: false);
        $messagesService = $this->messagesService($chat, $sync);
        try {
            $messagesService->send($access, $source, 'late reply', 'client-1', null);
            self::fail('Posting into a read_only_merged channel must fail.');
        } catch (DomainProblem $problem) {
            self::assertSame('messenger.channel_read_only_merged', $problem->errorCode);
            self::assertSame(409, $problem->httpStatus());
        }
        self::assertCount(1, $this->messages[self::TARGET_CHANNEL], 'Nothing leaks into the target channel.');

        // 4. Reading the source history requires the TARGET ACL (CF-15).
        $this->decisions = [];
        try {
            $messagesService->list($access, $source, null, null);
            self::fail('Reading a merged channel without target access must fail.');
        } catch (DomainProblem $problem) {
            self::assertSame('messenger.entity_access_denied', $problem->errorCode);
        }

        // Reading merged history requires an explicit 'view' action, not just visible: true.
        $this->decisions['sales.deal:'.self::TARGET_DEAL] = ['visible' => true, 'allowed_actions' => [], 'acl_version' => 7, 'lifecycle_state' => 'open'];
        try {
            $messagesService->list($access, $source, null, null);
            self::fail('Reading a merged channel without view action must fail.');
        } catch (DomainProblem $problem) {
            self::assertSame('messenger.entity_access_denied', $problem->errorCode);
        }

        $this->decisions['sales.deal:'.self::TARGET_DEAL] = ['visible' => true, 'allowed_actions' => ['view'], 'acl_version' => 7, 'lifecycle_state' => 'open'];
        $history = $messagesService->list($access, $source, null, null);
        self::assertSame(['m-1', 'm-2'], array_column($history, 'id'), 'Only the source history, read in place.');
        self::assertNotContains('m-9', array_column($history, 'id'));
    }

    public function test_binding_migration_and_entity_authority_client_contract(): void
    {
        // Migration: is_revoked -> binding_state, read_only_merged channel mode, RLS FORCE restored.
        $statements = [];
        $recorder = $this->recordingConnection($statements);
        $migration = require dirname(__DIR__, 5).'/apps/messenger/database/migrations/2026_12_03_000001_alter_messenger_discussion_bindings_4state.php';
        self::assertSame('contract', $migration->ddlPhase());
        (new \ReflectionMethod($migration, 'upTenant'))->invoke($migration, $recorder, new RlsPolicyBuilder($recorder, 'messenger'));
        $sql = implode("\n", $statements);
        self::assertStringContainsString('CHECK (binding_state IN (%L, %L, %L, %L))', $sql);
        self::assertStringContainsString("v_sub, 'active', 'suspended_by_role', 'suspended_by_seat', 'revoked'", $sql);
        self::assertStringContainsString("CASE WHEN is_revoked THEN %L ELSE %L END", $sql);
        self::assertStringContainsString('DROP TRIGGER IF EXISTS realtime_from_entity_revoke', $sql);
        self::assertStringContainsString('CREATE OR REPLACE FUNCTION messenger.stage_realtime_entity_revoke_v1()', $sql);
        self::assertStringContainsString('AFTER INSERT OR UPDATE OF binding_state ON messenger.%I', $sql);
        self::assertStringContainsString("'ALTER TABLE messenger.%I DROP COLUMN is_revoked'", $sql);
        self::assertStringContainsString('last_acl_version bigint NOT NULL DEFAULT 0', $sql);
        self::assertStringContainsString("channel_mode text NOT NULL DEFAULT %L', v_ch, 'normal'", $sql);
        self::assertStringContainsString("v_ch, 'normal', 'read_only_merged'", $sql);
        self::assertStringContainsString('NO FORCE ROW LEVEL SECURITY', $sql);
        self::assertSame(2, substr_count($sql, 'WITH (security_invoker = true)'));
        self::assertGreaterThan(strpos($sql, 'NO FORCE ROW LEVEL SECURITY'), strrpos($sql, "%I FORCE ROW LEVEL SECURITY'"));
        self::assertStringNotContainsString('DROP POLICY', $sql, 'Existing InitPlan policies are preserved.');

        // Wire client: caller budget 200 ms -> no RPC; inside a transaction -> refused (S04).
        $sent = 0;
        $transport = new class($sent) implements WireTransportInterface {
            private int $sent;

            public function __construct(int &$sent)
            {
                $this->sent = &$sent;
            }

            public function send(WireRequest $request, string $audienceCell, int $timeoutMs): WireResponse
            {
                ++$this->sent;

                throw new RuntimeException('The transport must not be reached in this test.');
            }
        };
        $keys = new class implements KeyRingInterface {
            public function signingKey(string $issuerCell): WireKey
            {
                return new WireKey('k-'.$issuerCell, str_repeat('s', 40).$issuerCell);
            }

            public function verificationKey(string $issuerCell, string $kid): ?WireKey
            {
                return null;
            }
        };
        $protocol = new WireProtocol(new WireHeaderConfig('FlexCrm', 'messenger', ['central', 'crm', 'files', 'messenger', 'feed', 'ai'], 'central'), $keys);
        $refs = [['type' => 'sales.deal', 'id' => self::SOURCE_DEAL]];

        $idle = new WireEntityAuthorityClient($protocol, $transport, static fn (): array => []);
        try {
            $idle->resolveAccessBatch(Fixture::access(), 'discussion_bind', $refs, 200);
            self::fail('A 200 ms parent budget must not dispatch the Wire RPC.');
        } catch (DomainProblem $problem) {
            self::assertSame('messenger.entity_authority_budget_exhausted', $problem->errorCode);
            self::assertSame(504, $problem->httpStatus());
        }
        self::assertSame(0, $sent);

        // References the crm cell does not own are not sent at all.
        self::assertSame([], $idle->resolveAccessBatch(Fixture::access(), 'discussion_bind', [['type' => 'files.document', 'id' => self::SOURCE_DEAL]], 500));
        self::assertSame(0, $sent);

        $openTx = $this->createStub(ConnectionInterface::class);
        $openTx->method('transactionLevel')->willReturn(1);
        $inTransaction = new WireEntityAuthorityClient($protocol, $transport, static fn (): array => [$openTx]);
        try {
            $inTransaction->resolveAccessBatch(Fixture::access(), 'discussion_bind', $refs, 500);
            self::fail('External I/O inside a PG transaction must be refused.');
        } catch (RuntimeException $error) {
            self::assertStringContainsString('S04', $error->getMessage());
        }
        self::assertSame(0, $sent);

        // Without signed wire claims nothing is sent either (fail closed).
        try {
            $idle->resolveAccessBatch(Fixture::access(), 'discussion_bind', $refs, 201);
            self::fail('Missing signed FlexCrm-Context claims must fail closed.');
        } catch (DomainProblem $problem) {
            self::assertSame('messenger.entity_authority_unavailable', $problem->errorCode);
        }
        self::assertSame(0, $sent);
        self::assertSame(201, EntityAuthorityResolver::CALLER_MIN_BUDGET_MS);
    }

    private function sync(): EntityDiscussionSyncService
    {
        $decisions = &$this->decisions;
        $authority = new class($decisions) implements EntityAuthorityResolver {
            /** @var array<string, array{visible: bool, allowed_actions: list<string>, acl_version: ?int, lifecycle_state: ?string}> */
            private array $decisions;

            /** @param array<string, array{visible: bool, allowed_actions: list<string>, acl_version: ?int, lifecycle_state: ?string}> $decisions */
            public function __construct(array &$decisions)
            {
                $this->decisions = &$decisions;
            }

            public function resolveAccessBatch(MessengerAccess $access, string $purpose, array $refs, int $parentRemainingMs): array
            {
                $out = [];
                foreach ($refs as $ref) {
                    $key = $ref['type'].':'.$ref['id'];
                    if (isset($this->decisions[$key])) {
                        $out[$key] = $this->decisions[$key];
                    }
                }

                return $out;
            }
        };

        return new EntityDiscussionSyncService($this->transactions(), $this->channelRepository(), $this->createStub(EntitySubscriptions::class), $authority);
    }

    private function messagesService(SpaceChatGateway $chat, EntityDiscussionSyncService $sync): EntityDiscussionMessages
    {
        $database = $this->createStub(DatabaseManager::class);
        $database->method('getConnections')->willReturn([]);
        $hygiene = new ConnectionHygiene($database);

        $cache = $this->createStub(EntityAclCache::class);
        $cache->method('epochs')->willReturn([1, 3]);
        $cache->method('decision')->willReturn(true);
        $capabilities = $this->createStub(EntityCapabilityVerifier::class);
        $capabilities->method('allows')->willReturn(false);
        $policy = new CrmEntityChannelPolicy($this->createStub(EntityAclAuthority::class), $cache, $capabilities);

        $channels = $this->channelRepository();
        $subscriptions = $this->createStub(EntitySubscriptions::class);
        $events = $this->createStub(EntityDiscussionEvents::class);
        $ensure = new EnsureEntityChannelHandler($hygiene, $this->transactions(), $policy, $channels, $chat, $subscriptions, $events, $cache);

        return new EntityDiscussionMessages($ensure, $this->transactions(), $channels, $chat, $this->createStub(MentionFanOutQueue::class), $events, $sync,
            new ResolveDiscussionRepository($database));
    }

    private function chat(bool $expectSends): SpaceChatGateway
    {
        $messages = &$this->messages;

        return new class($messages, $expectSends) implements SpaceChatGateway {
            /** @var array<string, list<array{id: string, body: string}>> */
            private array $messages;

            /** @param array<string, list<array{id: string, body: string}>> $messages */
            public function __construct(array &$messages, private readonly bool $expectSends)
            {
                $this->messages = &$messages;
            }

            public function createEntityChannel(string $actorId, ?string $company = null, ?EntityReference $entity = null): string
            {
                throw new RuntimeException('No channel is provisioned in this scenario.');
            }

            public function history(string $space, string $channelId, ?string $cursor, ?string $actorId = null): array
            {
                return $this->messages[$channelId] ?? [];
            }

            public function search(string $space, string $channelId, string $actorId, string $text, ?string $cursor): array
            {
                throw new RuntimeException('Search must not run in this scenario.');
            }
            public function message(string $space, string $channelId, string $actorId, string $messageId): array
            {
                throw new RuntimeException('Lookup must not run in this scenario.');
            }
            public function edit(string $space, string $channelId, string $actorId, string $messageId, string $body, int $revision): array
            {
                throw new RuntimeException('Edit must not run in this scenario.');
            }
            public function remove(string $space, string $channelId, string $actorId, string $messageId, int $revision): void
            {
                throw new RuntimeException('Delete must not run in this scenario.');
            }
            public function setReaction(string $space, string $channelId, string $actorId, string $messageId, string $emoji, bool $present): array
            {
                throw new RuntimeException('Reaction must not run in this scenario.');
            }

            public function sendToSpace(string $space, string $actorId, string $channelId, string $body, string $clientId, array $metadata = [], ?string $replyTo = null): array
            {
                if (! $this->expectSends) {
                    throw new RuntimeException('The chat gateway must not receive messages for a read_only_merged channel.');
                }
                $this->messages[$channelId][] = ['id' => $clientId, 'body' => $body];

                return ['id' => $clientId, 'position' => 1];
            }
        };
    }

    private function transactions(): MessengerTransaction
    {
        return new class implements MessengerTransaction {
            public function run(ScopeContext $scope, Closure $work): mixed
            {
                return $work();
            }
        };
    }

    private function channelRepository(): EntityChannelRepository
    {
        $channels = &$this->channels;

        return new class($channels) implements EntityChannelRepository {
            /** @var array<string, EntityChannel> */
            private array $channels;

            /** @param array<string, EntityChannel> $channels */
            public function __construct(array &$channels)
            {
                $this->channels = &$channels;
            }

            public function find(string $company, EntityReference $entity, bool $lockForShare = false): ?EntityChannel
            {
                return $company === Fixture::COMPANY_A ? ($this->channels[$entity->key()] ?? null) : null;
            }

            public function existsBatch(string $company, array $entities): array
            {
                return [];
            }

            public function lockProvisioning(string $company, EntityReference $entity): void {}

            public function create(string $company, EntityReference $entity, string $channelId): EntityChannel
            {
                throw new RuntimeException('No channel is provisioned in this scenario.');
            }

            public function rotate(string $company, EntityReference $entity, string $user, int $expectedVersion): ?int
            {
                return null;
            }

            public function recordMessage(string $company, EntityReference $entity, EntityChannel $channel, array $message): bool
            {
                throw new RuntimeException('Messages must not be recorded in this scenario.');
            }

            public function markReadOnlyMerged(string $company, EntityReference $source, string $targetTypeKey, string $targetId): ?EntityChannel
            {
                $current = $this->find($company, $source);
                if ($current === null) {
                    return null;
                }
                if ($current->isReadOnlyMerged()) {
                    if ($current->mergedInto() !== ['type' => $targetTypeKey, 'id' => $targetId]) {
                        throw new DomainProblem(ProblemCategory::Conflict, 'messenger.channel_already_merged', 'Already merged.');
                    }

                    return $current;
                }

                return $this->channels[$source->key()] = new EntityChannel(
                    $current->channelId,
                    $current->aclVersion,
                    $current->status,
                    $current->lastMessageSeq,
                    DiscussionBindingState::CHANNEL_MODE_READ_ONLY_MERGED,
                    $targetTypeKey,
                    $targetId,
                );
            }
        };
    }

    /**
     * @param list<string> $statements
     */
    private function recordingConnection(array &$statements): ConnectionInterface
    {
        return new class($statements) implements ConnectionInterface {
            /** @var list<string> */
            private array $statements;

            /** @param list<string> $statements */
            public function __construct(array &$statements)
            {
                $this->statements = &$statements;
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
                $this->statements[] = (string) $query;

                return null;
            }

            public function scalar($query, $bindings = [], $useReadPdo = true): mixed
            {
                return null;
            }

            public function select($query, $bindings = [], $useReadPdo = true, array $fetchUsing = []): array
            {
                $this->statements[] = (string) $query;

                return [];
            }

            public function cursor($query, $bindings = [], $useReadPdo = true, array $fetchUsing = []): Generator
            {
                yield from [];
            }

            public function insert($query, $bindings = []): bool
            {
                $this->statements[] = (string) $query;

                return true;
            }

            public function update($query, $bindings = []): int
            {
                $this->statements[] = (string) $query;

                return 0;
            }

            public function delete($query, $bindings = []): int
            {
                $this->statements[] = (string) $query;

                return 0;
            }

            public function statement($query, $bindings = []): bool
            {
                $this->statements[] = (string) $query;

                return true;
            }

            public function affectingStatement($query, $bindings = []): int
            {
                $this->statements[] = (string) $query;

                return 0;
            }

            public function unprepared($query): bool
            {
                $this->statements[] = (string) $query;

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
