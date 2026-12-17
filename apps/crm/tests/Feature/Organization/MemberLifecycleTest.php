<?php

declare(strict_types=1);

namespace FlexCrm\Tests\CrmCore\Feature\Organization;

use App\Operations\CrmOperationIntentDispatcher;
use App\Tenancy\SpaAssertionHttpAdmission;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexCrm\Modules\Access\Application\Services\SignedTariffGate;
use FlexCrm\Modules\Access\Domain\ValueObjects\CompiledPermissionCatalog;
use FlexCrm\Modules\Organization\Application\InvitationService;
use FlexCrm\Modules\Organization\Contracts\AccessProof;
use FlexCrm\Modules\Organization\Presentation\Http\Requests\ControlPlaneClaims;
use FlexCrm\Modules\VerticalHost\Domain\Contracts\VerticalRegistry;
use FlexCrm\Modules\VerticalHost\Infrastructure\Packman\CompiledVerticalRegistry;
use FlexCrm\Tests\CrmCore\Feature\OrgStructure\OrgHttpPostgresTestCase;
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Response;
use Tenant\Contracts\Runtime\TenantRuntime;
use Tenant\Data\Context\Purpose;

require_once dirname(__DIR__).'/OrgStructure/OrgRestApiTest.php';

#[Group('pg19-live')]
final class MemberLifecycleTest extends OrgHttpPostgresTestCase
{
    private string $employee;
    private string $directory;
    private string $pair;
    private int $issues = 0;
    private array $releases = [];
    private bool $outage = true;

    protected function setUp(): void
    {
        parent::setUp();
        $this->employee = UuidV7::generate();
        $this->admin->statement('GRANT CONNECT ON DATABASE "'.$this->database.'" TO crm_core_worker');
        $this->app->instance(VerticalRegistry::class, new CompiledVerticalRegistry());
        $this->app->instance(CompiledPermissionCatalog::class, CompiledPermissionCatalog::fromArray(json_decode(
            file_get_contents(dirname(__DIR__, 5).'/architecture/manifests/access-catalog.json'), true, flags: JSON_THROW_ON_ERROR,
        )));
        $this->admin->transaction(function (): void {
            foreach (['edit', 'invite'] as $action) {
                $this->admin->table('access.role_permissions')->insert([
                    'account_id' => self::ACCOUNT, 'role_id' => self::ROLE, 'module_key' => 'org', 'entity_key' => 'member',
                    'action' => $action, 'permission_key' => 'org.member.'.$action, 'data_scope' => 'company', 'effect' => 'allow',
                    'field_policy_json' => '{"default_mode":"read_write"}',
                ]);
            }
            $this->insertAccessRole($this->employee, 'employee', []);
            $this->admin->table('access.roles')->where('id', $this->employee)->update(['hierarchy_rank' => 80, 'scope_ceiling' => 'own']);
            $this->admin->table('access.roles')->where('id', self::ROLE)->update(['hierarchy_rank' => 10]);
        });
        $this->directory = sys_get_temp_dir().'/member-'.bin2hex(random_bytes(6));
        mkdir($this->directory, 0700);
        $this->pair = sodium_crypto_sign_keypair();
        $public = sodium_crypto_sign_publickey($this->pair);
        file_put_contents($this->directory.'/verification.json', json_encode(['keys' => ['test' => base64_encode($public)]], JSON_THROW_ON_ERROR));
        $this->app['config']->set('auth_idp.verification_key_directory', $this->directory);
        $this->app['config']->set('cache.stores.tenant', ['driver' => 'array']);
        $this->app['config']->set('database.connections.tenant_queue.password', self::liveValue('FLEXCRM_DB_PASSWORD_CRM_CORE_WORKER'));
        $this->app['config']->set('database.connections.tenant_queue.sslmode', 'prefer');
        $this->app['config']->set('database.tenant_route_keys', ['test' => self::encode($public)]);
        $canonical = new JcsCanonicalizer();
        $payload = [
            'schema_version' => 2, 'key_id' => 'test', 'account_id' => self::ACCOUNT, 'policy_epoch' => 1,
            'billing_state' => 'active', 'base_plan' => ['purchased_seats' => 10], 'features' => ['org.holding_mode' => true],
            'limits' => ['org.seats.max' => 10], 'expires_at' => gmdate('c', time() + 300), 'stale_until' => gmdate('c', time() + 600),
        ];
        $payload['signature_ed25519'] = $this->signature(SignedTariffGate::SNAPSHOT_DOMAIN_PREFIX.$canonical->canonicalizeValue($payload));
        // Both the host gate and the AzGuard tariff restriction must use this signed snapshot.
        $this->app->instance(SignedTariffGate::class, new SignedTariffGate(['test' => $public], static fn () => $canonical->canonicalizeValue($payload)));
        $this->controlPlane(function (string $operation, $call): array {
            if ($operation === 'release-seat') {
                $this->releases[] = $call->operationId;
                if ($this->outage) {
                    throw \FlexChassis\Wire\Client\WireTransportException::timeout();
                }
            }
            if (in_array($operation, ['release-seat', 'revoke-membership'], true)) {
                return ['ok' => true];
            }
            if ($operation === 'acquire-seat') {
                return ['seat_holder_id' => $this->member, 'allocation_ref' => UuidV7::generate()];
            }
            self::assertSame('issue-invitation', $operation);
            ++$this->issues;

            return ['invitation_id' => UuidV7::generate(), 'invitation_token' => bin2hex(random_bytes(32)), 'expires_at' => gmdate('c', time() + 3600)];
        });
    }

    protected function tearDown(): void
    {
        if (isset($this->directory)) {
            unlink($this->directory.'/verification.json');
            rmdir($this->directory);
        }
        parent::tearDown();
    }

    private static function encode(string $data): string
    {
        return sodium_bin2base64($data, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
    }

    private function signature(string $data): string
    {
        return self::encode(sodium_crypto_sign_detached($data, sodium_crypto_sign_secretkey($this->pair)));
    }

    private function admitted(Request $request, string $actor = self::ACTOR): \Tenant\Data\Context\Selection
    {
        $jcs = new JcsCanonicalizer();
        $body = self::encode($jcs->canonicalizeValue(['alg' => 'EdDSA', 'kid' => 'test', 'typ' => 'account-access+jwt'])).'.'
            .self::encode($jcs->canonicalizeValue([
                'iss' => $this->app['config']->get('auth_idp.issuer', 'https://id.flex1.ru'), 'aud' => self::ACCOUNT,
                'sub' => $actor, 'jti' => UuidV7::generate(), 'iat' => time(), 'exp' => time() + 300, 'rev_epoch' => 1, 'acc_rev_epoch' => 1,
            ]));
        $request->headers->set('FlexCrm-Company-Id', self::COMPANY);
        $this->app->instance('request', $request);

        return $this->app->make(SpaAssertionHttpAdmission::class)->admit($request, $body.'.'.$this->signature($body));
    }

    private function api(string $method, string $path, array $body = [], array $headers = [], string $actor = self::ACTOR): Response
    {
        $request = Request::create('/api/v1/org/'.$path, $method, server: [
            'HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json',
        ], content: json_encode((object) $body, JSON_THROW_ON_ERROR));
        $request->headers->add($headers + ['Idempotency-Key' => UuidV7::generate()]);

        return $this->dispatch($request, $this->admitted($request, $actor));
    }

    public function test_issue_replay_and_versioned_revoke_do_not_duplicate_or_expose_a_credential(): void
    {
        $data = ['delivery_email' => 'One@example.test', 'target_role_id' => $this->employee];
        $key = ['Idempotency-Key' => UuidV7::generate()];
        $receipt = self::json($this->api('POST', 'invitations', $data, $key), 201);
        self::assertEquals($receipt, self::json($this->api('POST', 'invitations', $data, $key), 201));
        $data['delivery_email'] = 'one@example.test';
        self::json($this->api('POST', 'invitations', $data), 409);
        self::assertSame(1, $this->issues);
        $page = self::json($this->api('GET', 'invitations?status=pending&limit=1'), 200);
        self::assertCount(1, $page['data']);
        $row = $page['data'][0];
        self::assertSame($receipt['id'], $row['id']);
        self::assertArrayNotHasKey('token_hash', $row);
        self::assertArrayNotHasKey('invitation_token', $row);
        self::json($this->api('DELETE', 'invitations/'.$row['id'], [], ['If-Match' => '"v1-00000000"']), 412);
        self::assertSame(204, $this->api('DELETE', 'invitations/'.$row['id'], [], ['If-Match' => $row['etag']])->getStatusCode());
        self::assertSame('revoked', $this->admin->table('org.invitations')->value('status'));
        self::json($this->api('POST', 'invitations', $data), 201);
        self::assertSame(2, $this->issues);
    }

    public function test_company_removal_replays_the_same_command_and_preserves_the_other_company(): void
    {
        $this->admin->table('org.company_members')->insert(['company_id' => $this->foreignCompany, 'user_id' => $this->member]);
        $preview = self::json($this->api('POST', 'members/'.$this->member.'/removal-preview', ['expectedVersion' => 1]), 200);
        self::assertTrue($preview['canRemove']);
        $path = 'companies/'.self::COMPANY.'/members';
        $body = ['user_id' => $this->member, 'previewRef' => $preview['previewRef']];
        $headers = ['If-Match' => $preview['membershipETag'], 'Idempotency-Key' => UuidV7::generate()];
        $response = $this->api('DELETE', $path, $body, $headers);
        $pending = self::json($response, 503);
        self::assertSame('1', $response->headers->get('Retry-After'));
        self::assertSame($pending['operationId'], self::json($this->api('DELETE', $path, $body, $headers), 503)['operationId']);
        $this->work();
        self::assertSame(204, $this->api('DELETE', $path, $body, $headers)->getStatusCode());
        self::assertSame([$this->foreignCompany], $this->admin->table('org.company_members')->where('user_id', $this->member)
            ->whereNull('deleted_at')->pluck('company_id')->all());
        self::assertSame('active', $this->admin->table('org.users')->where('id', $this->member)->value('seat_state'));
        self::assertSame(0, $this->admin->table('integration.carrier_intents')->count());
        self::assertSame(1, $this->admin->table('integration.events')->where('event_type', 'org.member.removed')->count());
    }

    private function accept(string $id, string $identity, string $email): array
    {
        $request = Request::create('/api/v1/org/invitations');
        $selection = $this->admitted($request);

        return $this->app->make(TenantRuntime::class)->run($selection, new Purpose('tenant:http'), function () use ($request, $id, $identity, $email): array {
            $claims = $this->app->make(ControlPlaneClaims::class)->capture($request);

            return $this->app->make(InvitationService::class)->accept($claims, [
                'invitation_id' => $id, 'identity_id' => $identity, 'target_role_id' => $this->employee,
                'profile' => ['full_name' => 'Member', 'email' => $email, 'locale' => 'ru', 'timezone' => 'Europe/Moscow', 'profile_version' => 1],
            ]);
        });
    }

    public function test_acceptance_contends_with_last_removal_and_grants_once_on_existing_seat(): void
    {
        $user = $this->foreignUser;
        $email = $this->admin->table('org.users')->where('id', $user)->value('email');
        $seat = UuidV7::generate();
        $this->admin->table('org.users')->where('id', $user)->update(['seat_allocation_ref' => $seat]);
        $invitation = self::json($this->api('POST', 'invitations', [
            'delivery_email' => $email, 'target_role_id' => $this->employee, 'department_id' => $this->departments[0],
        ]), 201);
        $lock = $this->runtimePdo();
        $lock->beginTransaction();
        try {
            $lock->prepare('SELECT pg_try_advisory_xact_lock(hashtextextended(?, 6101))')->execute(['org:member-removal:'.self::ACCOUNT]);
            $this->accept($invitation['id'], $user, $email);
            self::fail('Account lock was bypassed.');
        } catch (\FlexChassis\Kernel\Problem\DomainProblem $error) {
            self::assertSame(409, $error->httpStatus());
        } finally {
            $lock->rollBack();
        }
        self::assertSame('pending', $this->admin->table('org.invitations')->value('status'));
        $receipt = $this->accept($invitation['id'], $user, $email);
        self::assertSame($receipt, $this->accept($invitation['id'], $user, $email));
        self::assertSame($seat, $this->admin->table('org.users')->where('id', $user)->value('seat_allocation_ref'));
        self::assertSame(2, $this->admin->table('org.company_members')->where('user_id', $user)->whereNull('deleted_at')->count());
        self::assertSame(1, $this->admin->table('org.department_members')->where('user_id', $user)->count());
        self::assertSame([$this->employee], $this->admin->table('access.user_role_assignments')->where('principal_id', $user)->pluck('role_id')->all());
        self::json($this->api('DELETE', 'companies/'.self::COMPANY.'/members', ['user_id' => $this->member], [], $user), 403);
        $this->admitted($request = Request::create('/'), $user);
        $old = $request->attributes->get(AccessProof::REQUEST_ATTRIBUTE);
        $remove = 'companies/'.self::COMPANY.'/members';
        $key = ['Idempotency-Key' => UuidV7::generate()];
        self::json($this->api('DELETE', $remove, ['user_id' => $user], $key), 503);
        $this->work();
        self::assertSame(204, $this->api('DELETE', $remove, ['user_id' => $user], $key)->getStatusCode());
        $return = self::json($this->api('POST', 'invitations', [
            'delivery_email' => $email, 'target_role_id' => $this->employee, 'department_id' => $this->departments[0],
        ]), 201);
        $this->accept($return['id'], $user, $email);
        $this->admitted($request = Request::create('/'), $user);
        $new = $request->attributes->get(AccessProof::REQUEST_ATTRIBUTE);
        self::assertSame($old->roleId(), $new->roleId());
        self::assertSame($old->sessionKey(), $new->sessionKey());
        self::assertGreaterThan($old->sessionEpoch(), $new->sessionEpoch());
        self::assertGreaterThan($old->accessEpoch(), $new->accessEpoch());
        self::assertSame($return['id'], $this->admin->table('access.active_role_sessions')
            ->where('session_key', $new->sessionKey())->whereNull('invalidated_at')->sole()->assignment_id);
        $this->admitted($request = Request::create('/'), $user);
        self::assertSame($new->sessionEpoch(), $request->attributes->get(AccessProof::REQUEST_ATTRIBUTE)->sessionEpoch());
    }

    public function test_last_membership_queues_both_effects_once_and_pending_release_blocks_return(): void
    {
        self::assertFalse($this->admin->scalar("SELECT has_function_privilege('crm_core_runtime',
            'org.remove_company_member_v1(uuid,uuid,bigint,text,text)', 'EXECUTE')"));
        $this->admin->table('org.users')->where('id', $this->member)->update(['seat_allocation_ref' => UuidV7::generate()]);
        $path = 'companies/'.self::COMPANY.'/members';
        $this->admitted($request = Request::create('/'), $this->member);
        $oldProof = $request->attributes->get(AccessProof::REQUEST_ATTRIBUTE);
        $body = ['user_id' => $this->member];
        $headers = ['Idempotency-Key' => UuidV7::generate()];
        self::json($this->api('DELETE', $path, $body, $headers), 503);
        $this->work();
        self::assertSame(204, $this->api('DELETE', $path, $body, $headers)->getStatusCode());
        $member = $this->admin->table('org.users')->where('id', $this->member)->sole();
        self::assertSame('removed', $member->status);
        self::assertSame('deactivated', $member->seat_state);
        self::assertSame(2, $member->revocation_epoch);
        self::assertSame(1, $this->admin->table('integration.events')->where('event_type', 'org.user.deactivated')->count());
        self::assertSame(['cp.identity.revoke_membership', 'cp.quotas.release_seat'],
            $this->admin->table('integration.carrier_intents')->orderBy('intent_kind')->pluck('intent_kind')->all());
        $input = ['delivery_email' => $member->email, 'target_role_id' => $this->employee];
        self::json($this->api('POST', 'invitations', $input), 409);
        self::assertSame(0, $this->issues);
        self::assertSame(0, $this->admin->table('org.invitations')->count());
        self::assertSame(2, $this->admin->table('integration.carrier_intents')->count());
        $event = $this->admin->table('integration.events')->where('event_type', 'org.user.deactivated')->sole();
        $wakeups = $this->admin->table('tasks.wakeups')->where('wakeup_type', 'wfl.deactivated_reroute');
        self::assertSame($event->event_id, $wakeups->sole()->dedupe_key);
        $worker = new \Illuminate\Database\PostgresConnection($this->pdo($this->database, 'crm_core_worker',
            self::liveValue('FLEXCRM_DB_PASSWORD_CRM_CORE_WORKER')));
        foreach (['company_id', 'wakeup_type', 'dedupe_key', 'entity_type', 'entity_id', 'due_at', 'available_at', 'payload_json'] as $column) {
            self::assertTrue($worker->scalar("SELECT has_column_privilege('tasks.wakeups', ?, 'INSERT')", [$column]));
        }
        $schedule = function (string $company) use ($worker, $event): void {
            $worker->transaction(function () use ($company, $worker, $event): void {
                $this->bindFixtureScope($worker);
                (new \FlexCrm\Modules\Workflows\Infrastructure\Persistence\Repositories\PgWorkflowWakeups())->schedule(
                    $worker, $company, \FlexCrm\Modules\Tasks\Domain\Wakeup\WakeupTypeRegistry::DeactivatedReroute,
                    $event->event_id, 'org.user', $this->member, new \DateTimeImmutable());
            });
        };
        $schedule(self::COMPANY);
        try {
            $schedule($this->foreignCompany);
            self::fail('Worker scheduled a wakeup outside the verified company.');
        } catch (\PDOException $error) {
            self::assertSame('42501', $error->getCode());
        }
        self::assertSame(1, $wakeups->count());
        $intents = new \FlexChassis\Outbox\Intent\IntentWorker(
            $this->app->make(\FlexCrm\Modules\Organization\Infrastructure\Wire\ControlPlaneIdentityWireClient::class),
            rejectFloats: true);
        $pass = $intents->processPending($worker, 2);
        self::assertSame(1, $pass->completedCount);
        self::assertSame(1, $pass->uncertainCount);
        self::json($this->api('POST', 'invitations', $input), 409);
        self::assertSame(0, $this->issues);
        $this->outage = false;
        self::assertSame(1, $intents->reconcileUncertain($worker)->completedCount);
        self::assertGreaterThanOrEqual(2, count($this->releases));
        self::assertCount(1, array_unique($this->releases));
        self::assertSame(0, $intents->processPending($worker, 2)->claimedCount);
        $worker->disconnect();
        $invite = self::json($this->api('POST', 'invitations', $input), 201);
        self::assertSame(1, $this->issues);
        $this->admin->transaction(function () use ($member): void {
            $this->bindFixtureScope($this->admin);
            $effect = $this->admin->table('integration.effects')->where('effect_kind', 'org.member.deactivation')->sole();
            self::assertSame($this->member.':2', $effect->idempotency_key);
            $receipt = json_decode($effect->result_json, true, flags: JSON_THROW_ON_ERROR);
            foreach (['revoke', 'release'] as $side) {
                $intent = $this->admin->table('integration.carrier_intents')->where('idempotency_key', $receipt['operation'].':'.$side)->sole();
                self::assertSame('completed', $intent->state);
                self::assertSame($receipt[$side.'_id'], $intent->operation_id);
                self::assertSame($receipt[$side.'_digest'], $intent->input_digest);
                $remote = json_decode($intent->remote_receipt_json, true, flags: JSON_THROW_ON_ERROR);
                self::assertSame('applied', $remote['outcome']);
                self::assertSame($intent->operation_id, $remote['operation_id']);
            }
            self::assertTrue($this->admin->scalar('SELECT integration.member_removal_confirmed_v1(?,?,?,?)',
                [self::ACCOUNT, $this->member, 2, $member->seat_allocation_ref]));
        });
        $this->accept($invite['id'], $this->member, $member->email);
        $resumed = $this->admin->table('org.users')->where('id', $this->member)->sole();
        self::assertSame(3, $resumed->revocation_epoch);
        self::assertSame('active', $resumed->status);
        self::assertNotSame($member->seat_allocation_ref, $resumed->seat_allocation_ref);
        $this->admitted($request = Request::create('/'), $this->member);
        $proof = $request->attributes->get(AccessProof::REQUEST_ATTRIBUTE);
        self::assertSame($this->employee, $proof->roleId());
        self::assertGreaterThan($oldProof->sessionEpoch(), $proof->sessionEpoch());
        $this->admitted($request = Request::create('/'), $this->member);
        self::assertSame($proof->sessionEpoch(), $request->attributes->get(AccessProof::REQUEST_ATTRIBUTE)->sessionEpoch());
    }

    public function test_last_company_owner_cannot_be_removed_and_foreign_company_is_rejected(): void
    {
        $this->admin->transaction(function (): void {
            $this->admin->statement("SELECT set_config('flexcrm.allow_system_seed', 'on', true)");
            $owner = UuidV7::generate();
            $this->admin->table('access.roles')->insert([
                'id' => $owner, 'account_id' => self::ACCOUNT, 'code' => 'company_owner', 'name' => 'Owner',
                'scope_ceiling' => 'holding_all', 'hierarchy_rank' => 1, 'is_system' => true,
            ]);
            $this->insertWebSession($owner, $this->member);
        });
        $member = ['user_id' => $this->member];
        self::json($this->api('DELETE', 'companies/'.$this->foreignCompany.'/members', $member), 403);
        self::json($this->api('DELETE', 'companies/'.self::COMPANY.'/members', $member), 403);
        self::assertSame(0, $this->admin->table('crm.operation_intents')->count());
        self::assertSame(1, $this->admin->table('org.company_members')->where('user_id', $this->member)->whereNull('deleted_at')->count());
    }

    public function test_delivery_failure_then_resend_reuses_the_existing_signed_link(): void
    {
        $email = 'delivery@example.test';
        // One provider instance, shared across the tenant cache resets of independent HTTP requests.
        $cache = $this->createStub(\Illuminate\Contracts\Cache\Factory::class);
        $cache->method('store')->willReturn(new \Illuminate\Cache\Repository(new \Illuminate\Cache\ArrayStore()));
        $provider = \FlexCrm\Modules\Organization\Infrastructure\Identity\InvitationDeliverySimulator::class;
        $this->app->bind($provider, fn ($app) => new $provider(
            $app, $app->make(\FlexCrm\Modules\Organization\Application\Ports\CustodyEffectStore::class),
            $cache, $app->make(\Illuminate\Contracts\Encryption\Encrypter::class),
        ));
        $settings = ['CRM_INVITATION_SIMULATOR_DIR' => $this->directory, 'CRM_INVITATION_SIMULATOR_RECIPIENT' => $email,
            'CRM_INVITATION_SIMULATOR_FAIL_FIRST' => '1'];
        $previous = [];
        foreach ($settings as $key => $value) {
            $previous[$key] = getenv($key);
            putenv($key.'='.$value);
        }
        try {
            $input = ['delivery_email' => $email, 'target_role_id' => $this->employee];
            $issueKey = ['Idempotency-Key' => UuidV7::generate()];
            $first = self::json($this->api('POST', 'invitations', $input, $issueKey), 201);
            $file = $this->directory.'/'.$first['id'].'.json';
            self::assertSame('failed', $first['delivery_status']);
            self::assertFileDoesNotExist($file);
            self::assertSame('pending', $first['status']);
            self::assertEquals($first, self::json($this->api('POST', 'invitations', $input, $issueKey), 201));
            $item = self::json($this->api('GET', 'invitations'), 200)['data'][0];
            self::assertSame('failed', $item['delivery_status']);
            self::assertArrayNotHasKey('delivery_handle', $item);
            $url = 'invitations/'.$item['id'].'/resend';
            $headers = ['If-Match' => $item['etag'], 'Idempotency-Key' => UuidV7::generate()];
            $response = self::json($this->api('POST', $url, [], $headers), 200);
            self::assertSame('sent', $response['delivery_status']);
            self::assertSame($item['id'], $response['id']);
            self::assertSame('pending', $response['status']);
            self::assertFileExists($file);
            $message = json_decode(file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
            $hash = $this->admin->scalar("SELECT encode(token_hash, 'hex') FROM org.invitations WHERE id = ?", [$item['id']]);
            self::assertTrue(hash_equals($hash, hash('sha256', $message['invitation_token'])));
            unlink($file);
            self::assertEquals($response, self::json($this->api('POST', $url, [], $headers), 200));
            self::assertFileDoesNotExist($file);
            self::assertSame(1, $this->issues);
            self::assertSame(204, $this->api('DELETE', 'invitations/'.$item['id'], [], ['If-Match' => $item['etag']])->getStatusCode());
            self::json($this->api('POST', $url, [], ['If-Match' => $item['etag']]), 409);
            self::assertFileDoesNotExist($file);
        } finally {
            if (isset($file) && is_file($file)) {
                unlink($file);
            }
            foreach ($previous as $key => $value) {
                putenv($value === false ? $key : $key.'='.$value);
            }
        }
    }

    public function test_old_invitation_cannot_reopen_company_when_another_company_keeps_the_seat(): void
    {
        $email = $this->admin->table('org.users')->where('id', $this->member)->value('email');
        $this->admin->table('org.users')->where('id', $this->member)->update(['seat_allocation_ref' => UuidV7::generate()]);
        $this->admin->table('org.company_members')->insert(['company_id' => $this->foreignCompany, 'user_id' => $this->member]);
        $old = self::json($this->api('POST', 'invitations', [
            'delivery_email' => $email, 'target_role_id' => $this->employee,
        ]), 201);
        $path = 'companies/'.self::COMPANY.'/members';
        $headers = ['Idempotency-Key' => UuidV7::generate()];
        self::json($this->api('DELETE', $path, ['user_id' => $this->member], $headers), 503);
        $this->work();
        self::assertSame(204, $this->api('DELETE', $path, ['user_id' => $this->member], $headers)->getStatusCode());
        try {
            $this->accept($old['id'], $this->member, $email);
            self::fail('A pre-removal invitation cannot restore the removed membership.');
        } catch (\PDOException $error) {
            self::assertSame('55P03', $error->getCode());
            self::assertStringContainsString('stale_invitation', $error->getMessage());
        }
        self::assertSame([$this->foreignCompany], $this->admin->table('org.company_members')
            ->where('user_id', $this->member)->whereNull('deleted_at')->pluck('company_id')->all());
        self::assertSame(0, $this->admin->table('integration.effects')->where('effect_kind', 'cp.quotas.acquire_seat')->count());
        self::assertSame('pending', $this->admin->table('org.invitations')->value('status'));
    }

    public function test_global_removal_does_not_restore_surviving_memberships_after_both_receipts(): void
    {
        $email = $this->admin->table('org.users')->where('id', $this->member)->value('email');
        $this->admin->table('org.users')->where('id', $this->member)->update(['seat_allocation_ref' => UuidV7::generate()]);
        $this->admin->table('org.company_members')->insert(['company_id' => $this->foreignCompany, 'user_id' => $this->member]);
        $input = ['delivery_email' => $email, 'target_role_id' => $this->employee];
        $old = self::json($this->api('POST', 'invitations', $input), 201);
        $this->outage = false;
        $result = $this->request('DELETE', '/api/v1/org/members/'.$this->member, headers: ['Idempotency-Key' => UuidV7::generate()]);
        self::assertSame(204, $result->getStatusCode(), (string) $result->getContent());
        $worker = new \Illuminate\Database\PostgresConnection($this->pdo($this->database, 'crm_core_worker',
            self::liveValue('FLEXCRM_DB_PASSWORD_CRM_CORE_WORKER')));
        $intents = new \FlexChassis\Outbox\Intent\IntentWorker(
            $this->app->make(\FlexCrm\Modules\Organization\Infrastructure\Wire\ControlPlaneIdentityWireClient::class),
            rejectFloats: true);
        $intents->processPending($worker, 2);
        $worker->disconnect();
        self::assertSame(2, $this->admin->table('integration.carrier_intents')->where('state', 'completed')->count());
        self::assertSame(2, $this->admin->table('org.company_members')->where('user_id', $this->member)->whereNull('deleted_at')->count());
        self::assertSame('org.command_in_progress', self::json($this->api('POST', 'invitations', $input), 409)['error_code']);
        self::assertSame(1, $this->issues);
        try {
            $this->accept($old['id'], $this->member, $email);
            self::fail('Legacy account removal still has live company assignments.');
        } catch (\PDOException $error) {
            self::assertSame('55P03', $error->getCode());
            self::assertStringContainsString('previous_removal_pending', $error->getMessage());
        }
        self::assertSame('removed', $this->admin->table('org.users')->where('id', $this->member)->value('status'));
        self::assertSame(0, $this->admin->table('integration.effects')->where('effect_kind', 'cp.quotas.acquire_seat')->count());
    }

    public function test_lost_issue_reply_keeps_the_address_and_original_operation_until_replay(): void
    {
        $id = UuidV7::generate();
        $operations = [];
        $this->controlPlane(static function (string $operation, $call) use (&$operations, $id): array {
            self::assertSame('issue-invitation', $operation);
            $operations[] = $call->operationId;
            if (count($operations) === 1) {
                throw \FlexChassis\Wire\Client\WireTransportException::timeout();
            }

            return ['invitation_id' => $id, 'token_hash' => hash('sha256', random_bytes(32)), 'expires_at' => gmdate('c', time() + 3600)];
        });
        $input = ['delivery_email' => 'lost@example.test', 'target_role_id' => $this->employee];
        $key = ['Idempotency-Key' => UuidV7::generate()];
        self::json($this->api('POST', 'invitations', $input, $key), 503);
        self::assertSame(0, $this->admin->table('org.invitations')->count());
        self::json($this->api('POST', 'invitations', $input), 409);
        $result = self::json($this->api('POST', 'invitations', $input, $key), 201);
        self::assertSame($id, $result['id']);
        self::assertSame('unconfirmed', $result['delivery_status']);
        self::assertSame([$result['operationId'], $result['operationId']], $operations);
        self::assertSame(1, $this->admin->table('org.invitations')->count());
    }

    public function test_signed_definitive_rejection_releases_address_for_corrected_issue(): void
    {
        $calls = 0;
        $authority = $this->controlPlane(static function (string $operation, $call) use (&$authority, &$calls) {
            self::assertSame('issue-invitation', $operation);
            if (++$calls === 1) {
                return $authority->response($call, $authority->failure(
                    new \FlexChassis\Wire\WireError('validation_failed', 422, 'Invalid delivery.'), null));
            }

            return ['invitation_id' => UuidV7::generate(), 'invitation_token' => bin2hex(random_bytes(32)), 'expires_at' => gmdate('c', time() + 3600)];
        });
        $input = ['delivery_email' => 'correct@example.test', 'target_role_id' => $this->employee];
        $key = ['Idempotency-Key' => UuidV7::generate()];
        self::json($this->api('POST', 'invitations', $input, $key), 422);
        self::json($this->api('POST', 'invitations', $input, $key), 409);
        self::json($this->api('POST', 'invitations', $input + ['expires_in_seconds' => 3600]), 201);
        self::assertSame(2, $calls);
        self::assertSame(1, $this->admin->table('org.invitations')->count());
    }

    public function test_invitation_role_options_project_only_assignable_values(): void
    {
        $options = self::json($this->api('GET', 'invitations/role-options'), 200);
        self::assertContains($this->employee, array_column($options['data'], 'id'));
        self::assertNotContains(self::ROLE, array_column($options['data'], 'id'));
        foreach ($options['data'] as $option) {
            self::assertSame(['id', 'label'], array_keys($option));
        }
        $ordinary = UuidV7::generate();
        $this->admin->table('org.users')->insert([
            'id' => $ordinary, 'full_name' => 'Ordinary member', 'email' => 'ordinary-role-options@example.test',
        ]);
        $this->admin->table('org.company_members')->insert(['company_id' => self::COMPANY, 'user_id' => $ordinary]);
        $this->insertWebSession($this->employee, $ordinary);
        self::json($this->api('GET', 'invitations/role-options', actor: $ordinary), 403);
    }

    public function test_role_with_unregistered_grant_is_excluded_before_wire_or_reservation(): void
    {
        $this->admin->table('access.role_permissions')->insert([
            'account_id' => self::ACCOUNT, 'role_id' => $this->employee,
            'module_key' => 'crm', 'entity_key' => 'calendar.events',
            'action' => 'read', 'permission_key' => 'calendar.events.read',
            'data_scope' => 'own', 'effect' => 'allow', 'field_policy_json' => '{"default_mode":"hidden"}',
        ]);

        $options = self::json($this->api('GET', 'invitations/role-options'), 200);
        self::assertNotContains($this->employee, array_column($options['data'], 'id'));
        $denied = self::json($this->api('POST', 'invitations', [
            'delivery_email' => 'unregistered@example.test', 'target_role_id' => $this->employee,
        ]), 403);
        self::assertSame('access.role_assignment_forbidden', $denied['error_code']);
        self::assertSame(0, $this->issues);
        self::assertSame(0, $this->admin->table('integration.effects')->where('effect_kind', 'org.invitation.address')->count());
    }

    public function test_hidden_invitation_role_is_denied_before_wire_or_reservation(): void
    {
        $this->admin->table('access.role_permissions')->where('role_id', self::ROLE)
            ->where('permission_key', 'org.member.invite')->update([
                'field_policy_json' => '{"default_mode":"read_write","fields":{"target_role_id":{"mode":"hidden"}}}',
            ]);
        self::assertSame(['data' => []], self::json($this->api('GET', 'invitations/role-options'), 200));
        $denied = self::json($this->api('POST', 'invitations', [
            'delivery_email' => 'limited@example.test', 'target_role_id' => $this->employee,
        ]), 403);
        self::assertSame('access.field_write_forbidden', $denied['error_code']);
        self::assertFalse($denied['retryable']);
        self::assertStringNotContainsString($this->employee, $denied['detail']);
        self::assertSame(0, $this->issues);
        self::assertSame(0, $this->admin->table('integration.effects')->where('effect_kind', 'org.invitation.address')->count());
    }

    private function work(): void
    {
        $registry = ['keyId' => 'test', 'expiresAt' => time() + 60, 'workers' => [[
            'accountId' => self::ACCOUNT, 'companyId' => self::COMPANY, 'actorId' => self::ACTOR,
            'activeRoleId' => self::ROLE, 'activeRoleSlug' => 'auditor', 'orgEpoch' => (string) $this->epoch(),
            'incarnation' => self::INCARNATION, 'generation' => self::GENERATION,
        ]]];
        $registry['signature'] = $this->signature("crm-operation-workers/v1\0".(new JcsCanonicalizer())->canonicalizeValue($registry, zeroFloat: true));
        $previous = getenv('FLEXCRM_OPERATION_REGISTRY');
        putenv('FLEXCRM_OPERATION_REGISTRY='.json_encode($registry, JSON_THROW_ON_ERROR));
        $this->app['config']->set('database.connections.pgsql.username', 'crm_core_worker');
        try {
            self::assertSame(1, $this->app->make(CrmOperationIntentDispatcher::class)->dispatch(self::ACCOUNT, self::COMPANY));
        } finally {
            putenv($previous === false ? 'FLEXCRM_OPERATION_REGISTRY' : 'FLEXCRM_OPERATION_REGISTRY='.$previous);
            $this->app['config']->set('database.connections.pgsql.username', 'crm_core_runtime');
        }
    }
}
