<?php

declare(strict_types=1);

namespace FlexCrm\CrmCore\Tests\Feature\Quotas;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Organization\Domain\Problems\OrganizationProblems;
use FlexChassis\Kernel\Database\TenantSqlTransaction;
use FlexChassis\Kernel\Scope\SchemaSearchPath;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Kernel\Scope\TenantBindingExpectation;
use FlexChassis\Outbox\Intent\IntentWorker;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Runtime\TenantSqlGuard;
use FlexChassis\Wire\Client\WireClient;
use FlexChassis\Wire\Client\WireTransportException;
use FlexChassis\Wire\Jcs\JcsDigest;
use FlexChassis\Wire\Server\WireCall;
use FlexChassis\Wire\WireError;
use FlexChassis\Wire\WireProtocol;
use FlexChassis\Wire\WireResponse;
use FlexCrm\Modules\Organization\Application\InvitationService;
use FlexCrm\Modules\Organization\Application\Actions\AcquireQuotaCustodyAction;
use FlexCrm\Modules\Organization\Application\Quotas\ThreePhaseSeatCustodyService;
use FlexCrm\Modules\Organization\Infrastructure\Repositories\PgCustodyRepository;
use FlexCrm\Modules\Organization\Contracts\CompanyTreeService;
use FlexCrm\Modules\Organization\Contracts\Data\CompanyNode;
use FlexCrm\Modules\Organization\Contracts\Data\OrgActorContext;
use FlexCrm\Modules\Organization\Contracts\Data\TreeMoveResult;
use FlexCrm\Modules\Organization\Infrastructure\Persistence\PgConnectionResolver;
use FlexCrm\Modules\Organization\Infrastructure\Persistence\PgOrgTransactionManager;
use FlexCrm\Modules\Organization\Infrastructure\Wire\ControlPlaneIdentityWireClient;
use FlexCrm\Tests\CrmCore\Feature\OrgStructure\OrgHttpPostgresTestCase;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;

require_once dirname(__DIR__).'/OrgStructure/OrgRestApiTest.php';

#[Group('pg-integration')]
final class ClassBSeatCustodyRaceTest extends OrgHttpPostgresTestCase
{
    #[TestWith(['23505'])]
    #[TestWith(['23514'])]
    #[TestWith(['domain'])]
    public function test_failed_local_insert_enqueues_release_and_a_timeout_preserves_uncertain_custody(string $failure): void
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
            $service->acquire($this->claims($holder), 'failed-local', 'org.seats.max', $holder, JcsDigest::ofCanonical('{}')->value,
                static function (): void {},
                static function () use ($worker, $holder, $existingEmail, $failure): void {
                    if ($failure === 'domain') {
                        throw new WireError('membership_revoked', 403, 'Membership is inactive.');
                    }
                    $values = $failure === '23505' ? ['email' => $existingEmail] : [
                        'email' => $holder.'@example.test', 'is_company_owner' => true, 'seat_state' => 'frozen_over_quota',
                    ];
                    $worker->table('org.org_users')->insert($values + ['id' => $holder, 'full_name' => 'Rejected']);
                });
            self::fail('The permanent local failure must roll back finalization.');
        } catch (QueryException $error) {
            self::assertSame($failure, $error->errorInfo[0]);
        } catch (WireError|DomainProblem $error) {
            self::assertSame('domain', $failure);
            self::assertSame('membership_revoked', $error->errorCode);
        }
        self::assertSame($before, $this->admin->table('org.org_users')->count());
        self::assertSame('failed', $this->admin->table('integration.effects')->where('idempotency_key', 'failed-local')->value('status'));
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
            $service->acquire($this->claims($holder), 'outage', 'org.seats.max', $holder, JcsDigest::ofCanonical('{}')->value,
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
        } catch (WireError|DomainProblem $error) {
            self::assertSame('org.control_plane_unavailable', $error->errorCode);
            self::assertSame(503, ($error instanceof DomainProblem ? $error->httpStatus() : $error->status));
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

    public function test_company_and_invitation_custody_failures_enqueue_compensation_and_member_removal_dispatches_release(): void
    {
        $seatAllocation = UuidV7::generate();
        $capacityAllocation = UuidV7::generate();
        $releasedSeats = [];
        $releasedCapacities = [];
        $outage = false;
        $this->controlPlane(function (string $slug, WireCall $call) use ($seatAllocation, $capacityAllocation, &$releasedSeats, &$releasedCapacities, &$outage): array|WireResponse {
            if ($outage) {
                return new WireResponse(503, ['Content-Type' => 'application/problem+json'], '{}');
            }
            $body = $call->payload();

            return match ($slug) {
                'acquire-capacity' => ['allocation_ref' => $capacityAllocation, 'resource_id' => $body->resource_id],
                'release-capacity' => ($releasedCapacities[] = $body->allocation_ref) !== '' ? ['allocation_ref' => $body->allocation_ref, 'resource_id' => $body->resource_id] : [],
                'acquire-seat' => ['allocation_ref' => $seatAllocation, 'seat_holder_id' => $body->seat_holder_id],
                'release-seat' => ($releasedSeats[] = $body->allocation_ref ?? 'legacy') !== '' ? ['allocation_ref' => $body->allocation_ref ?? $seatAllocation, 'seat_holder_id' => $body->seat_holder_id] : [],
                'revoke-membership' => ['revoked' => true],
            };
        });

        $delegate = $this->app->make(CompanyTreeService::class);
        $this->app->instance(CompanyTreeService::class, new class($delegate) implements CompanyTreeService {
            public function __construct(private readonly CompanyTreeService $inner) {}

            public function createCompany(
                OrgActorContext $context, string $name, string $kind, ?string $parentCompanyId = null,
                ?string $shortName = null, ?string $inn = null, ?string $kpp = null, ?string $ogrn = null,
                bool $isHoldingRoot = false, bool $isPrimary = false, ?string $companyId = null,
                ?string $capacityAllocationRef = null,
            ): CompanyNode {
                throw OrganizationProblems::validationFailed('Simulated local company persistence failure.');
            }

            public function moveSubtree(OrgActorContext $context, string $companyId, ?string $newParentCompanyId): TreeMoveResult
            {
                return $this->inner->moveSubtree($context, $companyId, $newParentCompanyId);
            }

            public function archiveCompany(OrgActorContext $context, string $companyId): int
            {
                return $this->inner->archiveCompany($context, $companyId);
            }
        });
        $companyFail = $this->request('POST', '/api/v1/org/companies', ['name' => 'Rollback Co', 'kind' => 'legal_entity'],
            ['Idempotency-Key' => 'company-phase2-fail'], mode: 'holding_all');
        self::assertSame('org.validation_failed', self::json($companyFail, 422)['error_code']);
        self::assertSame('pending', $this->admin->table('integration.carrier_intents')
            ->where('intent_kind', 'cp.quotas.release_capacity')->value('state'));

        $inviteId = UuidV7::generate();
        $invitee = UuidV7::generate();
        $this->admin->insert("INSERT INTO org.org_invitations (id, company_id, delivery_email, token_hash,
            intended_role_id, invited_by_user_id, expires_at) VALUES (?, ?, 'dup@acme.ru', decode(?, 'hex'), ?, ?, '2099-01-01')",
            [$inviteId, self::COMPANY, bin2hex(random_bytes(32)), self::ROLE, self::ACTOR]);
        $existingEmail = $this->admin->table('org.org_users')->where('id', self::ACTOR)->value('email');
        $inviteClaims = array_replace($this->claims(self::ACTOR), ['active_role_slug' => 'auditor']);
        try {
            $this->tenant(fn () => $this->app->make(InvitationService::class)->accept(
                $inviteClaims,
                [
                    'invitation_id' => $inviteId, 'identity_id' => $invitee, 'target_role_id' => self::ROLE,
                    'profile' => ['full_name' => 'Dup', 'email' => $existingEmail, 'locale' => 'ru', 'timezone' => 'UTC', 'profile_version' => 1],
                ],
            ));
            self::fail('Duplicate email must fail Phase 2.');
        } catch (QueryException $error) {
            self::assertSame('23505', $error->errorInfo[0]);
        }
        self::assertSame('pending', $this->admin->table('integration.carrier_intents')
            ->where('intent_kind', 'cp.quotas.release_seat')->value('state'));

        $outage = true;
        $outageInviteId = UuidV7::generate();
        $this->admin->insert("INSERT INTO org.org_invitations (id, company_id, delivery_email, token_hash,
            intended_role_id, invited_by_user_id, expires_at) VALUES (?, ?, 'outage@acme.ru', decode(?, 'hex'), ?, ?, '2099-01-01')",
            [$outageInviteId, self::COMPANY, bin2hex(random_bytes(32)), self::ROLE, self::ACTOR]);
        try {
            $this->tenant(fn () => $this->app->make(InvitationService::class)->accept(
                $inviteClaims,
                [
                    'invitation_id' => $outageInviteId, 'identity_id' => UuidV7::generate(), 'target_role_id' => self::ROLE,
                    'profile' => ['full_name' => 'Outage', 'email' => 'outage@example.test', 'locale' => 'ru', 'timezone' => 'UTC', 'profile_version' => 1],
                ],
            ));
            self::fail('Control Plane outage must fail closed.');
        } catch (WireError|DomainProblem $error) {
            self::assertSame(503, ($error instanceof DomainProblem ? $error->httpStatus() : $error->status));
            self::assertSame('org.control_plane_unavailable', $error->errorCode);
        }
        self::json($this->request('GET', '/api/v1/org/users'), 200);

        $outage = false;
        $this->admin->table('org.org_users')->where('id', $this->member)->update(['seat_allocation_ref' => $seatAllocation]);
        $removal = $this->request('DELETE', '/api/v1/org/members/'.$this->member, headers: ['Idempotency-Key' => 'remove-allocated-member']);
        self::assertSame(204, $removal->getStatusCode(), (string) $removal->getContent());
        [$service, $worker] = $this->worker(self::ACTOR);
        $intents = new IntentWorker($service, rejectFloats: true);
        self::assertSame(0, $intents->processPending($worker)->failedCount);
        self::assertSame([$capacityAllocation], $releasedCapacities);
        self::assertGreaterThanOrEqual(2, count($releasedSeats));
        self::assertSame([$seatAllocation], array_values(array_unique($releasedSeats)));
        self::assertSame(0, $this->admin->table('integration.carrier_intents')->where('state', '!=', 'completed')->count());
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
        $wire = $this->app->make(ControlPlaneIdentityWireClient::class);
        $custody = new PgCustodyRepository($connections, $wire, $wire, $this->app);
        $service = new ThreePhaseSeatCustodyService(new AcquireQuotaCustodyAction($transactions, $custody, $custody));

        return [$service, $worker];
    }

    private function claims(string $actor): array
    {
        return [
            'account_id' => self::ACCOUNT, 'incarnation' => self::INCARNATION, 'company_id' => self::COMPANY, 'company_mode' => 'scoped',
            'actor_id' => $actor, 'active_role_id' => self::ROLE, 'active_role_slug' => 'company_member',
            'role_revision' => 1, 'policy_epoch' => 1, 'access_epoch' => 1, 'org_epoch' => $this->epoch(),
            'issuer_cell' => 'crm', 'audience_cell' => 'central',
            'issued_at_unix_ms' => 0, 'nonce' => str_repeat('0', 32), 'hop_count' => 0,
        ];
    }
}
