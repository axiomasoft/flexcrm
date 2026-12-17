<?php

declare(strict_types=1);

namespace FlexCrm\ControlPlane\Tests\Feature\GlobalIdentity;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexCrm\Central\Providers\CrmTenantInvitationAcceptor;
use FlexCrm\Modules\Identity\Contracts\RequiresInvitationIssuerContext;
use FlexCrm\Modules\Identity\Contracts\TenantInvitationAcceptor;
use FlexCrm\Modules\Identity\Infrastructure\IdentityService;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/IdentityInvariantsH1H4Test.php';

#[Group('identity-integration')]
final class InvitationAcceptanceWireTest extends TestCase
{
    private const string MIGRATION = '2026_12_18_000001_add_identity_invitation_issuer_context.php';
    private const string ACCEPT = '/api/v1/identity/invitations/accept';

    public function test_issue_receipt_preserves_the_original_issuer_and_legacy_acceptance_claims_are_never_replaced(): void
    {
        IdentityFeatureHarness::with(function (IdentityFeatureHarness $fixture): void {
            self::assertInstanceOf(CrmTenantInvitationAcceptor::class, $fixture->app->make(TenantInvitationAcceptor::class));
            $actor = $fixture->identity('issuer@example.test');
            $recipient = $fixture->identity();
            $account = $fixture->account($actor, 'invitation');
            $role = UuidV7::generate();
            $body = [
                'account_id' => $account['account'], 'company_id' => $account['company'], 'invited_by_identity_id' => $actor,
                'target_role_id' => UuidV7::generate(), 'delivery_email' => 'delivery@example.test', 'expires_in_seconds' => 3600,
            ];
            $operation = UuidV7::generate();
            $issue = static fn () => $fixture->wire('issue-invitation', $account, $actor, $role, $body, $operation);
            $reply = $issue();
            self::assertSame(200, $reply->getStatusCode());
            $first = $fixture->body($reply)['data'];
            self::assertArrayHasKey('invitation_token', $first);
            self::assertArrayNotHasKey('token_hash', $first);
            $query = $fixture->db->table('identity.cp_identities_invitations')->where('id', $first['invitation_id']);
            $read = static fn (): object => (clone $query)->sole();
            $issuer = json_decode($read()->issuer_context, true, flags: JSON_THROW_ON_ERROR);
            self::assertEqualsCanonicalizing([...RequiresInvitationIssuerContext::ISSUER_FIELDS, 'invitation_id', 'target_role_id'], array_keys($issuer));
            self::assertSame($actor, $issuer['actor_id']);
            self::assertSame($role, $issuer['active_role_id']);
            self::assertSame($body['target_role_id'], $issuer['target_role_id']);
            $replay = $fixture->body($issue())['data'];
            self::assertArrayNotHasKey('invitation_token', $replay);
            self::assertSame(hash('sha256', $first['invitation_token']), $replay['token_hash']);
            self::assertSame($issuer, json_decode($read()->issuer_context, true, flags: JSON_THROW_ON_ERROR));
            self::assertSame(1, $fixture->db->table('identity.cp_identities_invitations')->count());

            $key = 'same-acceptance';
            $accept = static function (string $command) use ($fixture, $first) {
                $fixture->cookies = [];
                $fixture->login();

                return $fixture->call('POST', self::ACCEPT, ['invitation_token' => $first['invitation_token']],
                    ['Idempotency-Key' => $command]);
            };
            $query->update(['issuer_context' => null]);
            $pending = $accept($key);
            self::assertSame(409, $pending->getStatusCode());
            self::assertSame('identity.invitation_reissue_required', $fixture->body($pending)['error_code']);
            self::assertNull($read()->accepting_identity);
            self::assertNull($read()->acceptance_key);
            $query->update(['accepting_identity' => $recipient, 'acceptance_key' => hash('sha256', $key)]);
            self::assertSame(503, $accept($key)->getStatusCode());
            $query->update(['issuer_context' => json_encode(['actor_id' => $recipient], JSON_THROW_ON_ERROR)]);
            self::assertSame(503, $accept($key)->getStatusCode());
            self::assertSame(409, $accept('different-key')->getStatusCode());
            self::assertSame(hash('sha256', $key), $read()->acceptance_key);
            self::assertNull($read()->accepted_at);
            $query->update(['issuer_context' => null, 'accepted_at' => now()]);
            $accepted = $accept($key);
            self::assertSame(200, $accepted->getStatusCode());
            self::assertSame($recipient, $fixture->body($accepted)['org_user_id']);
            self::assertSame([], $fixture->eventPayloads('identity.membership.granted'));
        }, additionalMigrations: [self::MIGRATION]);
    }

    public function test_retry_keeps_the_trusted_profile_and_does_not_reconstruct_a_missing_snapshot(): void
    {
        IdentityFeatureHarness::with(function (IdentityFeatureHarness $fixture): void {
            // An unconfigured origin fails closed before cURL and leaves a real claim for reconciliation.
            $fixture->app['config']->set('auth_idp.crm_wire_origin', '');
            $actor = $fixture->identity('issuer@example.test');
            $identities = $fixture->app->make(IdentityService::class);
            $recipient = $identities->create(IdentityFeatureHarness::EMAIL, str_repeat('Я', 201), null, IdentityFeatureHarness::PASSWORD);
            $account = $fixture->account($actor, 'retry');
            $issue = $fixture->wire('issue-invitation', $account, $actor, UuidV7::generate(), [
                'account_id' => $account['account'], 'company_id' => $account['company'], 'invited_by_identity_id' => $actor,
                'target_role_id' => UuidV7::generate(), 'delivery_email' => 'delivery@example.test', 'expires_in_seconds' => 3600,
            ], UuidV7::generate());
            self::assertSame(200, $issue->getStatusCode());
            $data = $fixture->body($issue)['data'];
            $query = $fixture->db->table('identity.cp_identities_invitations')->where('id', $data['invitation_id']);
            $read = static fn (): object => (clone $query)->sole();
            $attempt = static function () use ($fixture, $data): void {
                $fixture->cookies = [];
                $fixture->login();
                $response = $fixture->call('POST', self::ACCEPT, ['invitation_token' => $data['invitation_token']],
                    ['Idempotency-Key' => 'repeat-profile']);
                self::assertSame(503, $response->getStatusCode());
                self::assertSame('identity.tenant_invitation_unavailable', $fixture->body($response)['error_code']);
            };
            $attempt();
            self::assertNull($read()->acceptance_key);
            self::assertNull($read()->acceptance_profile);
            $identities->updateProfile($recipient, ['full_name' => str_repeat('Я', 200)]);
            $attempt();
            $row = $read();
            self::assertSame($recipient, $row->accepting_identity);
            self::assertSame(hash('sha256', 'repeat-profile'), $row->acceptance_key);
            $profile = json_decode($row->acceptance_profile, true, flags: JSON_THROW_ON_ERROR);
            self::assertEqualsCanonicalizing(['email', 'full_name', 'locale', 'timezone', 'profile_version'], array_keys($profile));
            self::assertSame(IdentityFeatureHarness::EMAIL, $profile['email']);
            self::assertSame(200, mb_strlen($profile['full_name'], 'UTF-8'));
            $changed = $identities->updateProfile($recipient, ['full_name' => 'Updated Accountant']);
            self::assertGreaterThan($profile['profile_version'], $changed['profile_version']);
            $attempt();
            self::assertTrue($read()->acceptance_profile === $row->acceptance_profile);
            $query->update(['acceptance_profile' => null]);
            $attempt();
            self::assertNull($read()->acceptance_profile);
            self::assertNull($read()->accepted_at);
            self::assertSame([], $fixture->eventPayloads('identity.membership.granted'));
        }, additionalMigrations: [self::MIGRATION]);
    }
}
