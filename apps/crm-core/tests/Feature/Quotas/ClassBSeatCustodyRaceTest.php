<?php

declare(strict_types=1);

namespace FlexCrm\CrmCore\Tests\Feature\Quotas;

use FlexChassis\Kernel\Database\TenantSqlTransaction;
use FlexChassis\Kernel\Scope\SchemaSearchPath;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Kernel\Scope\TenantBindingExpectation;
use FlexChassis\Outbox\Intent\IntentWorker;
use FlexChassis\Outbox\Intent\UuidV7;
use FlexChassis\Runtime\TenantSqlGuard;
use FlexChassis\Wire\Client\WireClient;
use FlexChassis\Wire\Client\WireTransportException;
use FlexChassis\Wire\Jcs\JcsDigest;
use FlexChassis\Wire\Server\WireCall;
use FlexChassis\Wire\WireError;
use FlexChassis\Wire\WireProtocol;
use FlexCrm\Modules\OrgStructure\Application\Quotas\ThreePhaseSeatCustodyService;
use FlexCrm\Modules\OrgStructure\Infrastructure\Persistence\PgConnectionResolver;
use FlexCrm\Modules\OrgStructure\Infrastructure\Persistence\PgOrgTransactionManager;
use FlexCrm\Modules\OrgStructure\Infrastructure\Wire\ControlPlaneIdentityWireClient;
use FlexCrm\Tests\CrmCore\Feature\OrgStructure\OrgHttpPostgresTestCase;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use PHPUnit\Framework\Attributes\Group;

require_once dirname(__DIR__).'/OrgStructure/OrgRestApiTest.php';

#[Group('pg-integration')]
final class ClassBSeatCustodyRaceTest extends OrgHttpPostgresTestCase
{
    public function test_failed_local_insert_enqueues_release_and_a_timeout_preserves_uncertain_custody(): void
    {
        $holder = UuidV7::generate();
        $allocation = UuidV7::generate();
        $released = false;
        $releaseAttempts = 0;
        $releaseId = null;
        $this->controlPlane(function (string $slug, WireCall $call) use ($holder, $allocation, &$released, &$releaseAttempts, &$releaseId): array {
            $body = $call->payload();
            self::assertSame($holder, $body->seat_holder_id);
            if ($slug === 'acquire-seat') {
                $effect = $this->admin->table('integration.effects')->where('operation_id', $call->operationId)->first();
                self::assertSame('submitting', $effect?->status);
            } else {
                self::assertSame('release-seat', $slug);
                self::assertSame($allocation, $body->allocation_ref);
                self::assertSame($releaseId ??= $call->operationId, $call->operationId);
                $released = true;
                if (++$releaseAttempts === 1) {
                    throw WireTransportException::timeout();
                }
            }

            return ['allocation_ref' => $allocation, 'seat_holder_id' => $holder];
        });
        [$service, $worker] = $this->worker($holder);
        $before = $this->admin->table('org.org_users')->count();
        $existingEmail = $this->admin->table('org.org_users')->where('id', self::ACTOR)->value('email');
        try {
            $service->acquire($this->claims($holder), 'unique-email', 'org.seats.max', $holder, JcsDigest::ofCanonical('{}'),
                static function (): void {},
                static function () use ($worker, $holder, $existingEmail): void {
                    $worker->table('org.org_users')->insert(['id' => $holder, 'email' => $existingEmail, 'full_name' => 'Duplicate']);
                });
            self::fail('The unique email constraint should reject finalization.');
        } catch (QueryException $error) {
            self::assertSame('23505', $error->errorInfo[0]);
        }
        self::assertSame($before, $this->admin->table('org.org_users')->count());
        self::assertSame('failed', $this->admin->table('integration.effects')->where('idempotency_key', 'unique-email')->value('status'));
        $intent = $this->admin->table('integration.carrier_intents')->where('intent_kind', 'cp.quotas.release_seat');
        self::assertSame('pending', (clone $intent)->value('state'));
        self::assertFalse($released);
        $intents = new IntentWorker($service, rejectFloats: true);
        self::assertSame(1, $intents->processPending($worker)->uncertainCount);
        self::assertTrue($released);
        self::assertSame('uncertain', (clone $intent)->value('state'));
        self::assertSame(1, $intents->reconcileUncertain($worker)->completedCount);
        self::assertSame('completed', $intent->value('state'));
    }

    public function test_unconfirmed_acquisition_keeps_the_operation_for_replay_and_reads_remain_local(): void
    {
        $holder = UuidV7::generate();
        $allocation = UuidV7::generate();
        $operations = [];
        $this->controlPlane(static function (string $slug, WireCall $call) use (&$operations, $holder, $allocation): array {
            self::assertSame('acquire-seat', $slug);
            $operations[] = $call->operationId;
            if (count($operations) === 1) {
                throw WireTransportException::timeout();
            }

            return ['allocation_ref' => $allocation, 'seat_holder_id' => $holder];
        });
        [$service, $worker] = $this->worker($holder);
        $prepareCalls = 0;
        $persist = function () use ($worker, $holder, $allocation, &$prepareCalls, $service): void {
            $service->acquire($this->claims($holder), 'outage', 'org.seats.max', $holder, JcsDigest::ofCanonical('{}'),
                static function () use (&$prepareCalls): void { $prepareCalls++; },
                static function (string $operation, string $reference) use ($worker, $holder, $allocation): void {
                    self::assertSame($allocation, $reference);
                    self::assertNotSame('', $operation);
                    $worker->table('org.org_users')->insert([
                        'id' => $holder, 'email' => $holder.'@example.test', 'full_name' => 'Recovered',
                    ]);
                });
        };
        try {
            $persist();
            self::fail('An unknown outcome should fail closed.');
        } catch (WireError $error) {
            self::assertSame('control_plane_unavailable', $error->errorCode);
            self::assertSame(503, $error->status);
        }
        self::assertFalse($this->admin->table('org.org_users')->where('id', $holder)->exists());
        self::assertSame('submitting', $this->admin->table('integration.effects')->where('idempotency_key', 'outage')->value('status'));
        self::json($this->request('GET', '/api/v1/org/users'), 200);
        self::assertCount(1, $operations);
        $persist();
        $persist();
        self::assertCount(2, $operations);
        self::assertSame($operations[0], $operations[1]);
        self::assertSame(1, $prepareCalls);
        self::assertTrue($this->admin->table('org.org_users')->where('id', $holder)->exists());
    }

    /** @return array{ThreePhaseSeatCustodyService, Connection} */
    private function worker(string $actor): array
    {
        $this->admin->statement('GRANT CONNECT ON DATABASE "'.$this->database.'" TO crm_core_worker');
        $this->admin->statement(<<<'SQL'
            GRANT EXECUTE ON FUNCTION
                integration.allocate_effect_v1(uuid,uuid,uuid,text,varchar,uuid,varchar,text),
                integration.finalize_effect_cas_v1(uuid,uuid,text,uuid,text,boolean,smallint,jsonb,text),
                integration.enqueue_intent_v1(uuid,uuid,uuid,text,varchar,uuid,varchar,jsonb,timestamptz)
            TO crm_core_worker
            SQL);
        $this->app['config']->set('database.connections.custody_worker', array_replace(
            $this->admin->getConfig(),
            ['username' => 'crm_core_worker', 'password' => self::liveValue('FLEXCRM_DB_PASSWORD_CRM_CORE_WORKER')],
        ));
        $worker = $this->app['db']->connection('custody_worker');
        self::assertSame($this->database, $worker->scalar('SELECT pg_catalog.current_database()', [], false));
        self::assertSame('crm_core_worker', $worker->scalar('SELECT current_user', [], false));
        $scope = new ScopeContext(
            'flexcrm', self::ACCOUNT, self::INCARNATION, self::COMPANY, ScopeMode::Scoped, [self::COMPANY],
            $actor, self::ROLE, SchemaSearchPath::from(['org', 'integration', 'ext', 'pg_temp']),
            extensionGucs: ['vaulter.tenant_id' => null], activeRoleSlug: 'company_member', scopeGucNoun: 'company',
            binding: new TenantBindingExpectation(self::RESOURCE, self::INCARNATION, self::GENERATION),
        );
        $guard = new TenantSqlGuard();
        $connections = new PgConnectionResolver($worker, $guard);
        $transactions = new PgOrgTransactionManager($connections,
            static fn (callable $work): mixed => TenantSqlTransaction::run($worker, $scope,
                static fn (Connection $db): mixed => $guard->within($db, $scope, $work)), $guard);
        $service = new ThreePhaseSeatCustodyService($transactions, $connections, $this->app->make(WireClient::class),
            $this->app->make(WireProtocol::class)->headers, $this->app->make(ControlPlaneIdentityWireClient::class));

        return [$service, $worker];
    }

    private function claims(string $actor): array
    {
        return [
            'account_id' => self::ACCOUNT, 'incarnation' => self::INCARNATION, 'company_id' => self::COMPANY, 'company_mode' => 'scoped',
            'actor_id' => $actor, 'active_role_id' => self::ROLE, 'active_role_slug' => 'company_member',
            'role_revision' => 1, 'policy_epoch' => 1, 'access_epoch' => 1, 'org_epoch' => $this->epoch(),
            'issuer_cell' => 'crm-core', 'audience_cell' => 'control-plane',
            'issued_at_unix_ms' => 0, 'nonce' => str_repeat('0', 32), 'hop_count' => 0,
        ];
    }
}
