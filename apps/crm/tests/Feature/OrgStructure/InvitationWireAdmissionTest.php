<?php

declare(strict_types=1);

namespace FlexCrm\Tests\CrmCore\Feature\OrgStructure;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Runtime\FileSecrets;
use FlexChassis\Runtime\Wire\MountedWireKeys;
use FlexChassis\Wire\Signing\WireContext;
use FlexChassis\Wire\Signing\WireHeaderConfig;
use FlexChassis\Wire\WireOperation;
use FlexChassis\Wire\WireProtocol;
use FlexCrm\Modules\Organization\Presentation\Wire\OrgInternalWireController;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Response;

require_once __DIR__.'/OrgRestApiTest.php';

#[Group('pg-integration')]
final class InvitationWireAdmissionTest extends OrgHttpPostgresTestCase
{
    private const string PATH = '/internal/v1/org/accept-invitation';

    private string $keys;
    private string $invitation;
    private string $targetRole;
    private array $claims;

    public function test_only_signed_central_acceptance_enters_the_deployed_tenant_and_checks_the_locked_issuer(): void
    {
        $this->keys = sys_get_temp_dir().'/invitation-wire-'.bin2hex(random_bytes(8));
        mkdir($this->keys, 0700);
        try {
            foreach (['crm', 'central', 'files'] as $cell) {
                file_put_contents($this->keys.'/'.$cell.'.json', json_encode([
                    'active' => 'current', 'keys' => ['current' => base64_encode(random_bytes(32))],
                ], JSON_THROW_ON_ERROR));
            }
            $this->app['config']->set('org_structure.wire_key_directory', $this->keys);
            $this->seedInvitation();
            foreach ([['GET', self::PATH], ['POST', self::PATH.'/'], ['POST', self::PATH.'?q=1'],
                ['POST', '/internal/v1/org/get-company-tree']] as [$method, $uri]) {
                self::assertFalse(OrgInternalWireController::acceptsInvitation(Request::create($uri, $method)));
            }
            $tampered = $this->signed();
            $tampered->headers->set('FlexCrm-Context-Sig', 'invalid');
            self::assertSame(401, $this->send($tampered)->getStatusCode());
            foreach ([
                [['issuer_cell' => 'files'], 403], [['audience_cell' => 'files'], 403],
                [['incarnation' => UuidV7::generate()], 403], [['actor_id' => $this->member], 404],
                [['company_id' => $this->foreignCompany, 'actor_id' => $this->foreignUser], 404],
                [['active_role_slug' => 'system_account_owner'], 409],
                [['access_epoch' => $this->claims['access_epoch'] + 1], 409],
                [['role_revision' => $this->claims['role_revision'] + 1], 409],
                [['policy_epoch' => 2], 409], [['org_epoch' => $this->epoch() + 1], 409],
            ] as [$changes, $status]) {
                $response = $this->send($this->signed($changes));
                $body = json_decode((string) $response->getContent(), true);
                if (isset($changes['access_epoch']) || isset($changes['role_revision'])) {
                    self::assertTrue($body['problem']['retryable']);
                }
                self::assertSame($status, $response->getStatusCode(), array_key_first($changes).' '.($body['problem']['error_code'] ?? $body['error_code'] ?? 'unknown'));
            }
            self::assertSame(401, $this->send($this->signed(expired: true))->getStatusCode());

            $cache = $this->app['cache']->store('central');
            $route = 'tenant-route:v1:'.$this->accountId;
            $record = $cache->get($route);
            $invalid = $record;
            $invalid['signed_route']['signature'] = str_repeat('x', 86);
            $cache->put($route, $invalid);
            self::assertSame(503, $this->send($this->signed())->getStatusCode());
            $cache->put($route, $record);
            $row = $this->admin->table('org.org_invitations')->where('id', $this->invitation);
            self::assertSame('pending', (clone $row)->value('status'));

            $assignment = $this->admin->table('access.acc_user_role_assignments')
                ->where(['principal_id' => self::ACTOR, 'company_id' => self::COMPANY, 'role_id' => self::ROLE]);
            foreach (['expires_at', 'revoked_at'] as $field) {
                $assignment->update([$field => now()->subMinute()]);
                $this->claims['access_epoch'] = $this->accessEpoch();
                $denied = $this->send($this->signed());
                self::assertSame(409, $denied->getStatusCode(), $field);
                self::assertFalse(json_decode((string) $denied->getContent(), true, flags: JSON_THROW_ON_ERROR)['problem']['retryable']);
                self::assertSame('pending', (clone $row)->value('status'));
                $assignment->update([$field => null]);
            }
            $this->claims['access_epoch'] = $this->accessEpoch();
            self::assertSame(0, $this->admin->table('integration.effects')->where('effect_kind', 'cp.quotas.acquire_seat')->count());
            self::assertNull($this->admin->table('org.org_users')->where('id', $this->member)->value('seat_allocation_ref'));
            $this->admin->table('org.org_users')->where('id', $this->member)->update(['seat_allocation_ref' => UuidV7::generate()]);
            self::assertSame(422, $this->send($this->signed(name: str_repeat('Я', 201)))->getStatusCode());
            $request = $this->signed(name: str_repeat('Я', 200));
            $repeat = clone $request;
            $response = $this->send($request);
            self::assertSame(200, $response->getStatusCode());
            $result = json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame($this->member, $result['data']['org_user_id']);
            self::assertSame(409, $this->send($repeat)->getStatusCode());
            self::assertSame(200, $this->send($this->signed())->getStatusCode());
            self::assertSame($this->member, (clone $row)->value('accepted_by_identity_id'));
            $row->update(['invited_by_user_id' => $this->member]);
            self::assertSame(404, $this->send($this->signed())->getStatusCode());
        } finally {
            foreach (glob($this->keys.'/*.json') as $path) {
                unlink($path);
            }
            rmdir($this->keys);
        }
    }

    private function seedInvitation(): void
    {
        $this->invitation = UuidV7::generate();
        $this->targetRole = UuidV7::generate();
        $this->admin->transaction(function (): void {
            $this->app->make(\FlexCrm\Modules\Access\Contracts\DynamicPermissionRegistrar::class)
                ->register($this->admin, self::ACCOUNT, ['org.member.invite']);
            $this->admin->table('access.role_permissions')->insert([
                'account_id' => self::ACCOUNT, 'role_id' => self::ROLE, 'module_key' => 'org', 'entity_key' => 'member',
                'action' => 'invite', 'permission_key' => 'org.member.invite', 'data_scope' => 'company', 'effect' => 'allow',
                'field_policy_json' => '{"default_mode":"read_write"}',
            ]);
            $this->insertAccessRole($this->targetRole, 'employee', []);
            $this->admin->table('access.roles')->where('id', $this->targetRole)->update(['hierarchy_rank' => 80, 'scope_ceiling' => 'own']);
            $this->admin->table('access.roles')->where('id', self::ROLE)->update(['hierarchy_rank' => 10]);
        });
        $this->admin->insert(<<<'SQL'
            INSERT INTO org.org_invitations (id, company_id, delivery_email, token_hash, intended_role_id, invited_by_user_id, expires_at)
            VALUES (?, ?, 'delivery@example.test', decode(?, 'hex'), ?, ?, now() + interval '1 hour')
            SQL, [$this->invitation, self::COMPANY, bin2hex(random_bytes(32)), $this->targetRole, self::ACTOR]);
        $this->claims = [
            'account_id' => $this->accountId, 'company_id' => self::COMPANY, 'company_mode' => 'scoped',
            'actor_id' => self::ACTOR, 'active_role_id' => self::ROLE, 'active_role_slug' => 'auditor',
            'role_revision' => (int) $this->admin->table('access.acc_roles')->where('id', self::ROLE)->value('role_revision'),
            'access_epoch' => $this->accessEpoch(),
            'policy_epoch' => 1, 'org_epoch' => $this->epoch(), 'incarnation' => self::INCARNATION,
            'issuer_cell' => 'central', 'audience_cell' => 'crm', 'issued_at_unix_ms' => 0,
            'nonce' => str_repeat('0', 32), 'hop_count' => 0,
        ];
    }

    private function accessEpoch(): int
    {
        return (int) $this->admin->table('access.acc_epoch_fence')
            ->where(['principal_type' => 'user', 'principal_id' => self::ACTOR, 'company_id' => self::COMPANY])->value('access_epoch');
    }

    private function signed(array $override = [], bool $expired = false, string $name = 'Member'): Request
    {
        $claims = $override + $this->claims;
        $protocol = new WireProtocol(new WireHeaderConfig(
            'FlexCrm', $claims['issuer_cell'], $this->app['config']->array('wire.cells'), 'central',
            signatureSuffix: 'Context-Sig', scopeIdClaim: 'company_id', scopeModeClaim: 'company_mode',
        ), new MountedWireKeys(new FileSecrets($this->keys)), $expired ? static fn (): int => 0 : null);
        $signed = $protocol->request(
            new WireOperation('crm.org.accept_invitation', 'POST', self::PATH, true),
            WireContext::fromClaims($claims, $protocol->headers), $this->invitation, 'accept-'.$this->invitation,
            json_encode([
                'invitation_id' => $this->invitation, 'identity_id' => $this->member, 'target_role_id' => $this->targetRole,
                'profile' => ['full_name' => $name, 'email' => 'member@example.test', 'locale' => 'ru',
                    'timezone' => 'UTC', 'profile_version' => 1],
            ], JSON_THROW_ON_ERROR), 2000, '00-'.bin2hex(random_bytes(16)).'-'.bin2hex(random_bytes(8)).'-01',
        );
        $request = Request::create($signed->path, $signed->method, content: $signed->body);
        $request->headers->add($signed->headers);

        return $request;
    }

    private function send(Request $request): Response
    {
        $kernel = $this->app->make(Kernel::class);
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);

        return $response;
    }
}
