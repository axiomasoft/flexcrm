<?php

declare(strict_types=1);

namespace FlexCrm\Tests\CrmCore\Feature\OrgStructure;

use FlexChassis\Wire\WireError;
use FlexChassis\Wire\WireResponse;
use FlexCrm\Modules\OrgStructure\Application\MemberRemovalService;
use FlexCrm\Modules\OrgStructure\Application\Ports\OrgTransactionPort;
use FlexCrm\Modules\OrgStructure\Infrastructure\Persistence\PgConnectionResolver;
use FlexCrm\Modules\OrgStructure\Infrastructure\Wire\ControlPlaneIdentityWireClient;
use PHPUnit\Framework\Attributes\Group;

require_once __DIR__.'/OrgRestApiTest.php';

#[Group('pg-integration')]
final class MemberRemovalRevocationTest extends OrgHttpPostgresTestCase
{
    public function test_removal_commits_and_blocks_member_even_when_control_plane_returns_503(): void
    {
        $attempts = [];
        $this->controlPlane(static function (string $operation) use (&$attempts): WireResponse {
            $attempts[] = $operation;

            return new WireResponse(503, ['Content-Type' => 'application/problem+json'], '{}');
        });
        $key = MemberRemovalService::userStateCacheKey(self::ACCOUNT, $this->member);
        $this->tenant(fn () => $this->app['cache']->store('tenant')->put($key, ['status' => 'active'], 30), $this->member);
        self::json($this->request('GET', '/api/v1/org/users', actor: $this->member), 200);
        $this->tenant(fn () => self::assertSame(['status' => 'active'], $this->app['cache']->store('tenant')->get($key)), $this->member);

        $response = $this->request('DELETE', '/api/v1/org/members/'.$this->member, headers: ['Idempotency-Key' => 'remove-member']);
        self::assertSame(204, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame(['revoke-membership'], $attempts);
        $user = $this->admin->table('org.org_users')->where('id', $this->member)->first();
        self::assertSame('removed', $user->status);
        self::assertSame('deactivated', $user->seat_state);
        self::assertSame(2, (int) $user->revocation_epoch);
        $outbox = $this->admin->table('integration.events')->where('event_type', 'org.user.deactivated')->first();
        self::assertNotNull($outbox);
        self::assertSame($this->member, json_decode($outbox->payload_jcs, true, flags: JSON_THROW_ON_ERROR)['user_id']);
        self::assertSame('pending', $this->admin->table('integration.carrier_intents')
            ->where('intent_kind', 'cp.identity.revoke_membership')->value('state'));
        $this->tenant(fn () => self::assertNull($this->app['cache']->store('tenant')->get($key)), $this->member);
        self::assertSame('membership_revoked', self::json($this->request('GET', '/api/v1/org/users', actor: $this->member), 403)['error_code']);
    }

    public function test_runtime_cannot_write_administrative_columns_and_wire_refuses_open_transactions(): void
    {
        $pdo = $this->runtimePdo();
        try {
            $pdo->exec("UPDATE org.org_users SET status = 'removed'");
            self::fail('The runtime role has a direct grant on org_users.status.');
        } catch (\PDOException $error) {
            self::assertSame('42501', $error->getCode());
        }

        $this->controlPlane(static fn (): never => self::fail('Wire transport was called inside a tenant transaction.'));
        $this->tenant(function (): void {
            $tx = $this->app->make(OrgTransactionPort::class);
            $tx->run(function (): void {
                $db = $this->app->make(PgConnectionResolver::class)->connection();
                self::assertSame('crm_core_runtime', $db->scalar('SELECT current_user'));
                $rls = $db->selectOne("SELECT relrowsecurity, relforcerowsecurity FROM pg_catalog.pg_class WHERE oid = 'org.org_users'::regclass");
                self::assertTrue($rls->relrowsecurity);
                self::assertTrue($rls->relforcerowsecurity);
                try {
                    $this->app->make(ControlPlaneIdentityWireClient::class)->issueInvitation([], self::ACTOR, []);
                    self::fail('Wire did not refuse an active tenant transaction.');
                } catch (WireError $error) {
                    self::assertSame('wire.in_transaction', $error->errorCode);
                }
            });
        });
    }

    public function test_runtime_reconciles_seats_under_force_rls_and_protects_owners(): void
    {
        $limit = '{"features":{"org.holding_mode":true},"limits":{"org.seats.max":"1"}}';
        $this->admin->table('org.org_entitlement_cache')->update(['payload_json' => $limit, 'payload_jcs' => $limit]);
        $response = $this->request('POST', '/api/v1/org/seats/reconcile', headers: ['Idempotency-Key' => 'reconcile-seats']);
        self::assertSame(['frozen' => 2, 'unfrozen' => 0], self::json($response, 200));
        self::assertSame('active', $this->admin->table('org.org_users')->where('id', self::ACTOR)->value('seat_state'));
        self::assertSame('frozen_over_quota', $this->admin->table('org.org_users')->where('id', $this->member)->value('seat_state'));
    }
}
