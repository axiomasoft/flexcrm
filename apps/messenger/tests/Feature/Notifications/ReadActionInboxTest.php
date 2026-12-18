<?php

declare(strict_types=1);

namespace FlexCrm\Tests\Messenger;

use DateTimeImmutable;
use FlexChassis\Kernel\Database\TenantSqlTransaction;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Runtime\TenantSqlGuard;
use FlexChassis\Wire\Client\WireDeadlineBudget;
use FlexCrm\Messenger\MessengerAdmissionProof;
use FlexChassis\Kernel\Scope\{SchemaSearchPath, ScopeContext, ScopeMode, TenantBindingExpectation};
use FlexChassis\Runtime\FileSecrets;
use FlexChassis\Runtime\Wire\MountedWireKeys;
use FlexChassis\Testing\{PostgresAdmin, ServiceComponentTestCase, TestGuardConfig, TestResourceGuard};
use FlexChassis\Wire\Signing\{WireContext, WireHeaderConfig};
use FlexChassis\Wire\{WireOperation, WireProtocol, WireResponse, WireResult};
use FlexCrm\Modules\Messenger\Application\Ports\EntityDiscussions\EntityAclAuthority;
use FlexCrm\Modules\Messenger\Domain\EntityDiscussions\{EntityAccessDecision, EntityReference};
use FlexCrm\Modules\Messenger\Domain\MessengerAccess;
use FlexCrm\Modules\Notifications\Application\Actions\DispatchNotificationBatchHandler;
use FlexCrm\Modules\Notifications\Domain\RealtimePrincipal;
use FlexCrm\Modules\Notifications\Presentation\Wire\NotificationDispatchWireController;
use FlexCrm\Modules\Notifications\Presentation\Http\NotificationController;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\PostgresConnection;
use Illuminate\Http\Request;
use Illuminate\Testing\TestResponse;

final class ReadActionInboxTest extends ServiceComponentTestCase
{
    private const string PATH = '/api/v1/notifications';

    public function testInboxPagesAndMarksOnlyTheActiveCompanyAndRechecksTheFixtureOwner(): void
    {
        $binding = $this->runtimeConnection()->selectOne(
            'SELECT account_id, resource_ref, incarnation, recovery_generation FROM public.tenant_binding WHERE singleton',
        );
        self::assertNotNull($binding);
        $this->app['config']->set('runtime.tenant_binding', (array) $binding);
        $actor = UuidV7::generate();
        $role = UuidV7::generate();
        $selected = UuidV7::generate();
        $sibling = UuidV7::generate();
        $primary = $this->access($binding, $actor, $role, $selected, [$selected, $sibling]);
        $otherCompany = $this->access($binding, $actor, $role, $sibling, [$selected, $sibling]);
        $otherUser = $this->access($binding, UuidV7::generate(), $role, $selected, [$selected]);
        $task = UuidV7::generate();
        $neverVisible = UuidV7::generate();
        $owner = new class($task, $this->runtimeConnection()) implements EntityAclAuthority {
            public bool $visible = true;
            public int $reads = 0;

            public function __construct(private readonly string $task, private readonly \Illuminate\Database\Connection $db) {}

            public function evaluate(MessengerAccess $access, EntityReference $entity, bool $provisioning): EntityAccessDecision
            {
                return new EntityAccessDecision($this->visible && $entity->id === $this->task);
            }

            public function checkBatch(MessengerAccess $access, array $entities): array
            {
                // Even a synthetic owner must run outside Messenger's SQL transaction.
                if ($this->db->transactionLevel() !== 0 || $this->db->getPdo()->inTransaction()) {
                    throw new \RuntimeException('Inbox called its owner with a SQL transaction open.');
                }
                $this->reads++;
                $result = [];
                foreach ($entities as $entity) {
                    $result[$entity->key()] = $this->evaluate($access, $entity, provisioning: false)->allowed;
                }

                return $result;
            }
        };
        $this->app->instance(EntityAclAuthority::class, $owner);

        $oldest = $this->item($actor, 'tasks', $task, key: 'task-group');
        $otherEvent = $this->item($actor, 'tasks', $task, key: 'task-group');
        self::assertSame(2, $this->stage($primary, [$oldest, $otherEvent, $otherEvent]));
        self::assertSame(0, $this->stage($primary, [$otherEvent]));
        $group = $this->requestAs($primary, self::PATH.'?source=tasks')->assertOk()
            ->assertJsonPath('items.0.item_count', 2)->assertJsonPath('unread_count', 1);
        $created = $group->json('items.0.created_at');
        self::assertSame($created, (new DateTimeImmutable($created))->format(DATE_RFC3339_EXTENDED));
        $group->assertJsonPath('items.0.read_at', null);
        $groupId = $group->json('items.0.id');
        self::assertNotSame($task, $groupId);

        self::assertSame(1, $this->stage($otherCompany, [$this->item($actor, 'tasks', $task, key: 'task-group')]));
        self::assertSame(1, $this->stage($otherUser, [$this->item($otherUser->actorId, 'tasks', $task, key: 'task-group')]));
        $hidden = $this->requestAs($otherCompany, self::PATH)->assertOk()->assertJsonPath('unread_count', 1)->json('items.0.id');
        $unrelated = $this->requestAs($otherUser, self::PATH)->assertOk()->assertJsonPath('unread_count', 1)->json('items.0.id');
        foreach ([$hidden, $unrelated] as $foreign) {
            $this->requestAs($primary, self::PATH."/$foreign/read", 'POST')->assertNotFound();
            $this->requestAs($primary, self::PATH."/$foreign/open")->assertNotFound();
        }

        // Put a neutral row before the oldest allowed group, then fill a complete page above it.
        self::assertSame(1, $this->stage($primary, [$this->item($actor, 'tasks', $neverVisible)]));
        $batch = [];
        for ($i = 0; $i < 49; $i++) {
            $batch[] = $this->item($actor, 'tasks', $task);
        }
        self::assertSame(49, $this->stage($primary, $batch));
        self::assertSame(1, $this->stage($primary, [$this->item($actor, 'undiscovered', $neverVisible)]));
        $before = $this->requestAs($primary, self::PATH.'?source=tasks&unread_only=true')->assertOk()
            ->assertJsonCount(50, 'items')->assertJsonPath('unread_count', 51)
            ->assertJsonPath('items.49.status', 'neutral')->assertDontSee($neverVisible)
            ->assertDontSee('private-test-marker');
        $cursor = $before->json('next_cursor');
        self::assertSame($before->json('items.49.id'), $cursor);
        self::assertSame($groupId, $this->requestAs($primary, self::PATH."?source=tasks&after_id=$cursor")->assertOk()
            ->assertJsonCount(1, 'items')->assertJsonPath('next_cursor', null)->json('items.0.id'));
        $this->requestAs($primary, self::PATH.'?source=undiscovered')->assertOk()
            ->assertJsonCount(1, 'items')->assertJsonPath('items.0.status', 'neutral')
            ->assertDontSee('private-test-marker');

        $this->requestAs($primary, self::PATH."/$groupId/open")->assertOk()->assertJsonPath('ref.id', $task);
        $calls = $owner->reads;
        $owner->visible = false;
        $this->requestAs($primary, self::PATH."/$groupId/open")->assertOk()->assertJsonPath('status', 'neutral')
            ->assertJsonMissingPath('ref')->assertJsonMissingPath('title')->assertJsonMissingPath('preview')
            ->assertJsonMissingPath('payload_json')->assertDontSee($task)->assertDontSee('private-test-marker');
        self::assertSame($calls + 1, $owner->reads);
        self::assertSame(0, $this->stage($primary, [$otherEvent]));
        $this->requestAs($primary, self::PATH.'?source=tasks')->assertOk()->assertJsonPath('next_cursor', $cursor)
            ->assertJsonPath('unread_count', 51)->assertJsonPath('items.0.status', 'neutral')->assertDontSee($task);

        $viewOnly = new MessengerAccess($primary->scope, false, ['notifications.inbox.view']);
        $noView = new MessengerAccess($primary->scope, false, []);
        $this->requestAs($viewOnly, self::PATH)->assertOk()->assertJsonPath('unread_count', 52);
        $this->requestAs($viewOnly, self::PATH."/$groupId/open")->assertOk();
        $reads = $owner->reads;
        $this->requestAs($viewOnly, self::PATH."/$groupId/read", 'POST')->assertForbidden();
        $this->requestAs($viewOnly, self::PATH.'/read-all', 'POST')->assertForbidden();
        $this->requestAs($noView, self::PATH)->assertForbidden();
        $this->requestAs($noView, self::PATH."/$groupId/open")->assertForbidden();
        self::assertSame($reads, $owner->reads);
        $this->assertProofCapabilityDenial($viewOnly, $groupId, 'read');
        $this->assertProofCapabilityDenial($viewOnly, $groupId, 'readAll');
        $this->assertProofCapabilityDenial($noView, $groupId, 'index');
        $this->assertProofCapabilityDenial($noView, $groupId, 'open');
        $this->requestAs($primary, self::PATH)->assertOk()->assertJsonPath('unread_count', 52);

        $this->requestAs($primary, self::PATH."/$groupId/read", 'POST')->assertOk()->assertJsonPath('updated', 1);
        $read = $this->requestAs($primary, self::PATH."/$groupId/open")->assertOk()
            ->assertJsonPath('status', 'neutral')->assertJsonPath('created_at', $created)->json('read_at');
        self::assertIsString($read);
        self::assertSame($read, (new DateTimeImmutable($read))->format(DATE_RFC3339_EXTENDED));
        $this->requestAs($primary, self::PATH."/$groupId/read", 'POST')->assertOk()->assertJsonPath('updated', 0);
        $this->requestAs($primary, self::PATH.'/read-all', 'POST')->assertOk()->assertJsonPath('updated', 51);
        $this->requestAs($primary, self::PATH)->assertOk()->assertJsonPath('unread_count', 0);
        $this->requestAs($otherCompany, self::PATH)->assertOk()->assertJsonPath('unread_count', 1);
        $this->requestAs($otherUser, self::PATH)->assertOk()->assertJsonPath('unread_count', 1);
        $this->requestAs(null, self::PATH)->assertForbidden();
    }

    public function testReviewHintBelongsToOneSubmissionAndNeverFollowsAChangedAttempt(): void
    {
        $binding = $this->runtimeConnection()->selectOne('SELECT account_id, resource_ref, incarnation, recovery_generation FROM public.tenant_binding WHERE singleton');
        self::assertNotNull($binding);
        $this->app['config']->set('runtime.tenant_binding', (array) $binding);
        $company = UuidV7::generate();
        $access = $this->access($binding, UuidV7::generate(), UuidV7::generate(), $company, [$company]);
        $task = UuidV7::generate();
        $available = true;
        $owner = $this->createStub(EntityAclAuthority::class);
        $owner->method('checkBatch')->willReturnCallback(static function (MessengerAccess $access, array $entities) use ($task, &$available): array {
            $decisions = [];
            foreach ($entities as $entity) {
                $decisions[$entity->key()] = $available && $entity->id === $task;
            }
            return $decisions;
        });
        $this->app->instance(EntityAclAuthority::class, $owner);

        $first = $this->item($access->actorId, 'tasks', $task);
        $first->payload->version = 3;
        $first->payload->attempt_no = 1;
        $first->payload->review_state = 'pending';
        self::assertSame(1, $this->stage($access, [$first]));
        $original = $this->requestAs($access, self::PATH)->assertOk()->assertJsonPath('items.0.review.version', 3)
            ->assertJsonPath('items.0.review.attemptNo', 1)->assertJsonMissingPath('items.0.payload_json')->json('items.0.id');
        $this->requestAs($access, self::PATH."/$original/open")->assertOk()->assertJsonPath('review.version', 3)->assertJsonPath('review.attemptNo', 1);
        $second = $this->item($access->actorId, 'tasks', $task);
        $second->payload->version = 5;
        $second->payload->attempt_no = 2;
        $second->payload->review_state = 'pending';
        self::assertSame(1, $this->stage($access, [$second]));
        self::assertSame(0, $this->stage($access, [$first]));
        $this->requestAs($access, self::PATH)->assertOk()->assertJsonPath('items.0.review.version', 5)->assertJsonPath('items.0.review.attemptNo', 2)
            ->assertJsonPath('unread_count', 2);
        $this->requestAs($access, self::PATH."/$original/open")->assertOk()->assertJsonPath('review.version', 3)->assertJsonPath('review.attemptNo', 1);

        foreach ([['source' => null], ['review_state' => 'returned'], ['version' => '7'], ['version' => 9007199254740992],
            ['version' => 0], ['attempt_no' => 0], ['attempt_no' => 2147483648], ['attempt_no' => 1.5], ['attempt_no' => null]] as $invalid) {
            $item = $this->item($access->actorId, 'tasks', $task);
            $item->payload = (object) ($invalid + ['source' => 'tasks', 'task_id' => $task, 'version' => 7, 'attempt_no' => 3, 'review_state' => 'pending']);
            self::assertSame(1, $this->stage($access, [$item]));
            $this->requestAs($access, self::PATH)->assertOk()->assertJsonPath('items.0.status', 'available')->assertJsonMissingPath('items.0.review');
        }
        $comment = $this->item($access->actorId, 'tasks', $task);
        $comment->category = 'task.comment';
        $comment->payload = $second->payload;
        self::assertSame(1, $this->stage($access, [$comment]));
        $this->requestAs($access, self::PATH)->assertOk()->assertJsonMissingPath('items.0.review');
        $groupOne = $this->item($access->actorId, 'tasks', $task, key: 'ambiguous-review');
        $groupOne->payload = $first->payload;
        $groupTwo = $this->item($access->actorId, 'tasks', $task, key: 'ambiguous-review');
        $groupTwo->payload = $second->payload;
        self::assertSame(2, $this->stage($access, [$groupOne, $groupTwo]));
        $this->requestAs($access, self::PATH)->assertOk()->assertJsonPath('items.0.item_count', 2)->assertJsonMissingPath('items.0.review');
        $available = false;
        $this->requestAs($access, self::PATH."/$original/open")->assertOk()->assertJsonPath('status', 'neutral')
            ->assertJsonMissingPath('review')->assertJsonMissingPath('ref')->assertDontSee($task);
    }

    private function assertProofCapabilityDenial(MessengerAccess $access, string $id, string $operation): void
    {
        // Controller defense in depth: this fixture is a bound proof object, not a signed SPA admission.
        $request = Request::create(self::PATH, 'GET');
        $request->attributes->set(MessengerAccess::class, $access);
        $proof = new MessengerAdmissionProof($access, 'notifications.inbox.view', [
            'session_id' => UuidV7::generate(), 'assignment_id' => UuidV7::generate(),
            'role_revision' => 1, 'session_epoch' => 1, 'access_epoch' => 1,
            'org_scope_epoch' => 1, 'hierarchy_epoch' => 1, 'policy_epoch' => 1,
        ], $this->app->make(TenantSqlGuard::class), \WeakReference::create($request), MessengerAdmissionProof::fingerprint($request),
            hash('sha256', ''), (int) (microtime(true) * 1000) + 2000, WireDeadlineBudget::start(2000));
        $this->app->instance(MessengerAdmissionProof::class, $proof);
        try {
            $controller = $this->app->make(NotificationController::class);
            match ($operation) {
                'index' => $controller->index($request), 'open' => $controller->open($request, $id),
                'read' => $controller->read($request, $id), 'readAll' => $controller->readAll($request),
            };
            self::fail('Controller must deny the missing capability before repository SQL.');
        } catch (DomainProblem $problem) {
            self::assertSame(403, $problem->httpStatus());
            self::assertSame('messenger.access_denied', $problem->errorCode);
        } finally {
            $this->app->forgetInstance(MessengerAdmissionProof::class);
        }
    }

    public function testSignedDispatchAppliesOnlyCapSizedUniqueBatchesForACurrentProducer(): void
    {
        $binding = $this->runtimeConnection()->selectOne(
            'SELECT account_id, resource_ref, incarnation, recovery_generation FROM public.tenant_binding WHERE singleton',
        );
        self::assertNotNull($binding);
        $this->app['config']->set('runtime.tenant_binding', (array) $binding);

        $producer = $this->seedProducer($binding->account_id);
        $access = $this->access($binding, $producer['actor'], $producer['role'], $producer['company'], [$producer['company']]);
        $keys = sys_get_temp_dir().'/f35-wire-'.bin2hex(random_bytes(8));
        self::assertTrue(mkdir($keys, 0700));
        $environment = [
            'MESSENGER_WIRE_KEY_DIR' => $keys,
            'FLEXCRM_NOTIFICATIONS_TENANT_ACCOUNT_ID' => $binding->account_id,
            'FLEXCRM_NOTIFICATIONS_TENANT_RESOURCE_REF' => $binding->resource_ref,
            'FLEXCRM_NOTIFICATIONS_TENANT_INCARNATION' => $binding->incarnation,
            'FLEXCRM_NOTIFICATIONS_TENANT_RECOVERY_GENERATION' => $binding->recovery_generation,
        ];
        $previous = [];
        foreach ($environment as $name => $value) {
            $previous[$name] = getenv($name);
            putenv($name.'='.$value);
        }
        try {
            foreach (['crm', 'messenger', 'ai'] as $cell) {
                file_put_contents($keys.'/'.$cell.'.json', json_encode([
                    'active' => 'v1', 'keys' => ['v1' => base64_encode(random_bytes(32))],
                ], JSON_THROW_ON_ERROR));
            }
            $items = [];
            for ($i = 0; $i < 51; $i++) {
                $items[] = $this->item($access->actorId, 'tasks', UuidV7::generate());
            }
            $tooLarge = $this->signedDispatch($access, $producer, $keys, $items);
            self::assertSame(422, $tooLarge->status);
            $this->requestAs($access, self::PATH)->assertOk()->assertJsonPath('unread_count', 0);
            $foreign = $this->signedDispatch($access, $producer, $keys, [$items[0]], issuer: 'ai');
            self::assertSame(403, $foreign->status);

            $first = $this->signedDispatch($access, $producer, $keys, array_slice($items, 0, 50));
            self::assertSame(200, $first->status);
            self::assertSame(50, $first->data->accepted);
            $last = [$items[50]];
            $command = UuidV7::generate();
            $second = $this->signedDispatch($access, $producer, $keys, $last, $command);
            self::assertSame(200, $second->status);
            self::assertSame(1, $second->data->accepted);
            $before = $this->requestAs($access, self::PATH.'?source=tasks')->assertOk()
                ->assertJsonCount(50, 'items')->assertJsonPath('unread_count', 51);
            $cursor = $before->json('next_cursor');
            self::assertNotNull($cursor);
            self::assertSame($before->json('items.49.id'), $cursor);

            $replay = $this->signedDispatch($access, $producer, $keys, $last, $command);
            self::assertTrue($replay->replayed);
            self::assertSame(1, $replay->data->accepted);
            self::assertSame(0, $this->signedDispatch($access, $producer, $keys, $last)->data->accepted);

            $duplicate = $this->item($access->actorId, 'tasks', UuidV7::generate(), key: 'dedup-group');
            $grouped = $this->signedDispatch($access, $producer, $keys, [$duplicate, $duplicate]);
            self::assertSame(1, $grouped->data->accepted);

            $admin = $this->fixtureAdmin();
            self::assertSame(1, $admin->table('access.active_role_sessions')->where('id', $producer['session'])->increment('session_epoch'));
            $stale = $this->signedDispatch($access, $producer, $keys, [$this->item($access->actorId, 'tasks', UuidV7::generate())]);
            self::assertSame(403, $stale->status);
            $this->requestAs($access, self::PATH)->assertOk()->assertJsonPath('unread_count', 52);
            $this->requestAs($access, self::PATH."?source=tasks&after_id=$cursor")->assertOk()
                ->assertJsonCount(1, 'items')->assertJsonPath('items.0.status', 'neutral');
        } finally {
            foreach ($previous as $name => $value) {
                putenv($value === false ? $name : $name.'='.$value);
            }
            foreach (glob($keys.'/*.json') ?: [] as $file) {
                unlink($file);
            }
            rmdir($keys);
        }
    }

    private function signedDispatch(MessengerAccess $access, array $producer, string $keys, array $items,
        ?string $command = null, string $issuer = 'crm',
    ): WireResult {
        $protocol = new WireProtocol(new WireHeaderConfig(
            'FlexCrm', $issuer, ['central', 'crm', 'files', 'messenger', 'feed', 'ai'], 'central', 'Context-Sig', 'company_id', 'company_mode',
        ), new MountedWireKeys(new FileSecrets($keys)));
        $claims = WireContext::fromClaims([
            'account_id' => $access->scope->accountId, 'incarnation' => $access->scope->incarnation,
            'company_id' => $access->companyId, 'company_mode' => 'scoped', 'actor_id' => $access->actorId,
            'active_role_id' => $producer['role'], 'active_role_slug' => $producer['slug'],
            'role_revision' => $producer['role_revision'], 'policy_epoch' => $producer['policy_epoch'],
            'access_epoch' => $producer['access_epoch'], 'org_epoch' => $producer['org_epoch'],
            'issuer_cell' => $issuer, 'audience_cell' => 'messenger', 'issued_at_unix_ms' => (int) (microtime(true) * 1000),
            'nonce' => bin2hex(random_bytes(16)), 'hop_count' => 0,
        ], $protocol->headers);
        $command ??= UuidV7::generate();
        $path = NotificationDispatchWireController::PATH;
        $wireRequest = $protocol->request(
            new WireOperation(NotificationDispatchWireController::OPERATION, 'POST', $path),
            $claims, $command, $command, json_encode([
                'items' => $items, 'session_key' => $producer['key'], 'channel' => 'web_session',
                'session_epoch' => $producer['session_epoch'], 'assignment_id' => $producer['assignment'],
            ], JSON_THROW_ON_ERROR), 2500, '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01',
        );

        $request = Request::create($path, 'POST', content: $wireRequest->body);
        $request->headers->add($wireRequest->headers);
        $kernel = $this->app->make(Kernel::class);
        $reply = $kernel->handle($request);
        $kernel->terminate($request, $reply);

        return $protocol->verifyResponse($wireRequest, 'messenger', new WireResponse(
            $reply->getStatusCode(), $reply->headers->all(), $reply->getContent(),
        ))->result;
    }

    private function fixtureAdmin(): PostgresConnection
    {
        $runtime = $this->runtimeConnection();
        $guard = TestGuardConfig::forPrefix('flexcrm');
        $host = $runtime->getConfig('host');
        $guard->assertEnvironmentAndHost($host);
        $database = $runtime->getDatabaseName();
        $catalog = (new PostgresAdmin($host, (string) $runtime->getConfig('port'), $database,
            (string) getenv('TEST_PGUSERNAME'), (string) getenv('TEST_PGPASSWORD'),
        ))->catalog();
        (new TestResourceGuard($guard, $catalog))->assertOwnedDestructiveTarget($database);

        return new PostgresConnection($catalog->pdo(), $database);
    }

    private function seedProducer(string $account): array
    {
        $admin = $this->fixtureAdmin();
        $actor = UuidV7::generate();
        $company = UuidV7::generate();
        $role = UuidV7::generate();
        $assignment = UuidV7::generate();
        $session = UuidV7::generate();
        $key = hash('sha256', $session);
        $slug = 'notify_'.bin2hex(random_bytes(6));
        $label = 'c_'.str_replace('-', '', $company);
        $admin->transaction(function () use ($admin, $account, $actor, $company, $role, $assignment, $session, $key, $slug, $label): void {
            $admin->table('org.companies')->insert([
                'id' => $company, 'name' => 'Synthetic notification producer', 'kind' => 'legal_entity', 'label' => $label, 'path' => $label,
            ]);
            $admin->table('org.users')->insert([
                'id' => $actor, 'full_name' => 'Synthetic producer', 'email' => $actor.'@s06.test',
            ]);
            $admin->table('org.company_members')->insert(['company_id' => $company, 'user_id' => $actor]);
            $admin->table('access.roles')->insert([
                'account_id' => $account, 'id' => $role, 'company_id' => $company,
                'code' => $slug, 'name' => $slug, 'scope_ceiling' => 'company',
            ]);
            $admin->table('access.user_role_assignments')->insert([
                'id' => $assignment, 'principal_type' => 'user', 'principal_id' => $actor, 'role_id' => $role, 'company_id' => $company,
            ]);
            $admin->table('access.active_role_sessions')->insert([
                'account_id' => $account, 'id' => $session, 'session_id' => $session, 'active_assignment_id' => $assignment,
                'session_key' => $key, 'channel' => 'web_session', 'principal_type' => 'user', 'principal_id' => $actor,
                'company_id' => $company, 'active_role_id' => $role, 'assignment_id' => $assignment,
                'bound_role_revision' => 1, 'session_epoch' => 1,
            ]);
            // The producer fence reads the provisioned epoch. Empty isolated tenants need a fixture epoch.
            $admin->table('org.entitlement_cache')->insertOrIgnore([
                'id' => 1, 'account_id' => $account, 'policy_epoch' => 1, 'base_plan_version' => 'synthetic@1',
                'org_mode' => 'holding', 'payload_json' => '{}', 'payload_jcs' => '{}', 'key_id' => 'f35-fixture',
                'ed25519_sig' => str_repeat('0', 128),
                'issued_at' => $admin->raw('pg_catalog.clock_timestamp()'),
                'expires_at' => $admin->raw("pg_catalog.clock_timestamp() + interval '10 minutes'"),
                'stale_until' => $admin->raw("pg_catalog.clock_timestamp() + interval '10 minutes'"),
            ]);
        });
        $epochs = $admin->selectOne(<<<'SQL'
            SELECT r.role_revision, f.access_epoch, greatest(f.org_scope_epoch, h.hierarchy_epoch) AS org_epoch, e.policy_epoch
              FROM access.roles r
              JOIN access.epoch_fence f ON f.company_id = r.company_id AND f.principal_type = 'user' AND f.principal_id = ?
              JOIN org.tree_meta h ON h.id = 1
              JOIN org.entitlement_cache e ON e.id = 1 AND e.account_id = r.account_id
             WHERE r.id = ? AND e.expires_at > pg_catalog.clock_timestamp()
            SQL, [$actor, $role]);
        self::assertNotNull($epochs);

        return compact('company', 'actor', 'role', 'slug', 'assignment', 'session', 'key')
            + (array) $epochs + ['session_epoch' => 1];
    }

    private function access(object $binding, string $actor, string $role, string $company, array $visible): MessengerAccess
    {
        return new MessengerAccess(
            new ScopeContext('flexcrm', $binding->account_id, $binding->incarnation, $company, ScopeMode::Scoped, $visible,
                $actor, $role, SchemaSearchPath::from(['messenger', 'notifications', 'integration', 'ext', 'pg_temp']),
                scopeGucNoun: 'company', binding: new TenantBindingExpectation(
                    $binding->resource_ref, $binding->incarnation, $binding->recovery_generation,
                )), false, ['notifications.inbox.view', 'notifications.inbox.manage'],
        );
    }

    private function item(string $actor, string $source, string $task, ?string $key = null): object
    {
        return (object) [
            'source_event_id' => UuidV7::generate(),
            'recipient_id' => $actor,
            'category' => 'task.review',
            'coalescing_key' => $key,
            'payload' => (object) ['source' => $source, 'task_id' => $task, 'preview' => 'private-test-marker'],
        ];
    }

    private function stage(MessengerAccess $access, array $items): int
    {
        return TenantSqlTransaction::run($this->runtimeConnection(), $access->scope, fn (): int =>
            $this->app->make(DispatchNotificationBatchHandler::class)->handle($access->companyId, $items, publishRealtime: false));
    }

    private function requestAs(?MessengerAccess $access, string $path, string $method = 'GET'): TestResponse
    {
        $request = Request::create($path, $method, server: ['HTTP_ACCEPT' => 'application/json']);
        if ($access !== null) {
            // Fixed fixture attributes exercise existing realtime admission, independently of the signed SPA boundary.
            $request->attributes->set(MessengerAccess::class, $access);
            $request->attributes->set(RealtimePrincipal::class, new RealtimePrincipal($access->scope, hash('sha256', $access->actorId)));
        }
        $kernel = $this->app->make(Kernel::class);
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);

        return TestResponse::fromBaseResponse($response);
    }
}
