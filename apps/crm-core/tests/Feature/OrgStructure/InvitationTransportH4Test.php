<?php

declare(strict_types=1);

namespace FlexCrm\Tests\CrmCore\Feature\OrgStructure;

use FlexChassis\Outbox\Database\Migrations\IntegrationSchemaInstaller;
use FlexChassis\Outbox\Intent\UuidV7;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexChassis\Wire\Server\WireCall;
use FlexChassis\Wire\Signing\WireContext;
use FlexChassis\Wire\Tests\Support\WireFixture;
use FlexChassis\Wire\WireOperation;
use FlexChassis\Wire\WireProtocol;
use FlexCrm\Modules\GlobalIdentity\Contracts\SignedIdentityTokens;
use FlexCrm\Modules\GlobalIdentity\Contracts\SigningKeys;
use FlexCrm\Modules\GlobalIdentity\Contracts\TenantInvitationAcceptor;
use FlexCrm\Modules\GlobalIdentity\Domain\IdentityProblem;
use FlexCrm\Modules\GlobalIdentity\Infrastructure\Ed25519TokenCodec;
use FlexCrm\Modules\GlobalIdentity\Infrastructure\IdentityDatabase;
use FlexCrm\Modules\GlobalIdentity\Infrastructure\IdentityEvents;
use FlexCrm\Modules\GlobalIdentity\Infrastructure\IdentityService;
use FlexCrm\Modules\GlobalIdentity\Infrastructure\InvitationService;
use FlexCrm\Modules\OrgStructure\Application\Ports\OrgTransactionPort;
use FlexCrm\Modules\OrgStructure\Infrastructure\Persistence\PgConnectionResolver;
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Response;

require_once __DIR__.'/OrgRestApiTest.php';

#[Group('pg-integration')]
final class InvitationTransportH4Test extends OrgHttpPostgresTestCase
{
    public function test_authenticated_identity_with_different_email_accepts_over_signed_tenant_http(): void
    {
        $central = $this->controlDatabase();
        $root = dirname(__DIR__, 5);
        spl_autoload_register(static function (string $class) use ($root): void {
            $prefix = 'FlexCrm\\Modules\\GlobalIdentity\\';
            if (str_starts_with($class, $prefix)) {
                $file = $root.'/modules/control-plane/GlobalIdentity/src/'.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
                if (is_file($file)) {
                    require_once $file;
                }
            }
        });
        $database = $central->getDatabaseName();
        $central->unprepared('GRANT CREATE ON DATABASE "'.$database.'" TO cp_owner');
        $central->unprepared('GRANT CONNECT ON DATABASE "'.$database.'" TO cp_runtime');
        $config = $this->app['config']->get('database.connections.central');
        $this->app['config']->set('database.connections.control_plane', $config);
        $migrations = [
            $root.'/apps/control-plane/database/migrations/2026_01_01_000001_create_control_plane_provisioning_and_identity_tables.php',
            $root.'/modules/control-plane/GlobalIdentity/src/Infrastructure/Migrations/2026_01_01_000003_add_global_identity_auth_state.php',
        ];
        foreach ($migrations as $path) {
            $migration = require $path;
            $this->app['db']->connection('control_plane')->transaction($migration->up(...));
        }
        (new IntegrationSchemaInstaller())->install($central, ownerRole: 'cp_owner', executeRoles: ['cp_runtime'], daysBefore: 0, daysAhead: 0);
        $this->app['db']->purge('control_plane');
        $this->app['config']->set('database.connections.control_plane', array_replace($config, [
            'username' => 'cp_runtime', 'password' => self::liveValue('FLEXCRM_DB_PASSWORD_CP_RUNTIME'),
        ]));

        $identity = UuidV7::generate();
        $central->table('identity.cp_identities')->insert([
            ['id' => self::ACTOR, 'primary_email' => 'owner@acme.ru', 'full_name' => 'Owner'],
            ['id' => $identity, 'primary_email' => 'alice.personal@example.ru', 'full_name' => 'Alice'],
        ]);
        $cpDatabase = new IdentityDatabase();
        $events = new IdentityEvents();
        $identities = new IdentityService($cpDatabase, $events);
        // The fixture supplies an Ed25519 key pair instead of mounted IdP secrets.
        $signer = $this->invitationSigner();
        $invitations = new InvitationService($cpDatabase, $identities, $events, $signer);
        $token = null;
        $seatCalls = 0;
        $protocol = $this->controlPlane(static function (string $operation, WireCall $call)
            use ($identity, $invitations, $signer, &$token, &$seatCalls): array {
            $input = $call->payload();
            if ($operation === 'acquire-seat') {
                self::assertSame($identity, $input->seat_holder_id);
                $seatCalls++;

                return ['seat_holder_id' => $identity, 'allocation_ref' => self::ACTOR];
            }
            self::assertSame('issue-invitation', $operation);
            self::assertSame('alice.work@acme.ru', $input->delivery_email);
            self::assertObjectNotHasProperty('identity_id', $input);
            $invitation = $invitations->issue($input->account_id, $input->company_id, $input->target_role_id,
                $input->invited_by_identity_id, $input->delivery_email, $input->expires_in_seconds, $signer->prepare());
            $token = $invitation['invitation_token'];

            return $invitation;
        });
        $path = '/api/v1/org/invitations';
        $issued = self::json($this->request('POST', $path, [
            'delivery_email' => 'alice.work@acme.ru', 'target_role_id' => self::ROLE, 'department_id' => $this->departments[0],
        ], ['Idempotency-Key' => 'issue-alice']), 201);
        $id = $issued['id'];
        self::assertSame('pending', $issued['status']);
        self::assertIsString($token);
        self::assertSame(hash('sha256', $token),
            $this->admin->table('org.org_invitations')->where('id', $id)->selectRaw("pg_catalog.encode(token_hash, 'hex') AS digest")->first()->digest);
        $profile = $identities->profile($identity);
        $profile = array_intersect_key($profile, array_flip(['full_name', 'email', 'locale', 'timezone', 'profile_version']));
        $accept = fn (string $invitation, string $key): Response => $this->postAcceptance($protocol, $invitation, $identity, $profile, $key);
        $tenant = new class($accept) implements TenantInvitationAcceptor {
            public function __construct(private readonly \Closure $accept) {}

            public function accept(string $account, string $company, string $role, string $invitation, string $identity): void
            {
                \PHPUnit\Framework\Assert::assertSame(200, ($response = ($this->accept)($invitation, 'alice-accept'))->getStatusCode(),
                    (string) $response->getContent());
            }
        };
        self::assertSame($identity, $invitations->accept($identity, $token, $tenant, 'alice-accept')['org_user_id']);
        self::assertSame('alice.personal@example.ru', $this->admin->table('org.org_users')->where('id', $identity)->value('email'));
        self::assertSame($identity, $this->admin->table('org.org_invitations')->where('id', $id)->value('accepted_by_identity_id'));
        self::assertTrue($this->admin->table('org.org_department_members')->where([
            'company_id' => self::COMPANY, 'department_id' => $this->departments[0], 'user_id' => $identity,
        ])->exists());
        self::assertSame(2, $central->table('identity.cp_identities')->count());
        self::assertFalse($central->table('identity.cp_identities')->where('primary_email', 'alice.work@acme.ru')->exists());
        self::json($accept($id, 'alice-accept'), 200);
        self::assertSame('invitation_already_accepted', self::json($accept($id, 'another-accept'), 409)['problem']['error_code']);

        $expired = $this->seedInvitation(self::COMPANY, '2000-01-01');
        self::assertSame('invitation_expired', self::json($accept($expired, 'expired'), 410)['problem']['error_code']);
        $foreign = $this->seedInvitation($this->foreignCompany, '2099-01-01');
        self::assertSame(404, $accept($foreign, 'foreign')->getStatusCode());
        $this->tenant(function () use ($foreign): void {
            $tx = $this->app->make(OrgTransactionPort::class);
            $tx->run(function () use ($foreign): void {
                $db = $this->app->make(PgConnectionResolver::class)->connection();
                self::assertSame('crm_core_runtime', $db->scalar('SELECT current_user'));
                self::assertFalse($db->table('org.org_invitations')->where('id', $foreign)->exists());
            });
        });
        self::assertSame(1, $seatCalls);
        $this->expectException(IdentityProblem::class);
        $this->expectExceptionMessage('invitation_already_accepted');
        $invitations->accept($identity, $token, $tenant, 'another-accept');
    }

    private function seedInvitation(string $company, string $expires): string
    {
        $id = UuidV7::generate();
        $this->admin->insert("INSERT INTO org.org_invitations (id, company_id, delivery_email, token_hash,
            intended_role_id, invited_by_user_id, expires_at) VALUES (?, ?, 'alice.work@acme.ru', decode(?, 'hex'), ?, ?, ?)",
            [$id, $company, bin2hex(random_bytes(32)), self::ROLE, self::ACTOR, $expires]);

        return $id;
    }

    private function postAcceptance(WireProtocol $authority, string $invitation, string $identity, array $profile, string $key): Response
    {
        $operation = new WireOperation('crm-core.org.accept_invitation', 'POST', '/internal/v1/org/accept-invitation');
        $claims = array_replace(WireFixture::claims(), [
            'actor_id' => self::ACTOR, 'company_id' => self::COMPANY, 'active_role_slug' => 'auditor', 'org_epoch' => $this->epoch(),
            'policy_epoch' => 1, 'issuer_cell' => 'control-plane', 'nonce' => bin2hex(random_bytes(16)),
        ]);
        $wire = $authority->request($operation, WireContext::fromClaims($claims, $authority->headers), UuidV7::generate(), $key,
            json_encode(['invitation_id' => $invitation, 'identity_id' => $identity, 'target_role_id' => self::ROLE, 'profile' => $profile],
                JSON_THROW_ON_ERROR), 2000, WireFixture::TRACE);
        $request = Request::create($wire->path, $wire->method, content: $wire->body);
        $request->headers->add($wire->headers);

        return $this->dispatch($request, $this->tenantSelection(self::ACTOR, self::COMPANY));
    }

    private function invitationSigner(): SignedIdentityTokens
    {
        $keys = new class implements SigningKeys {
            private string $seed;

            public function __construct()
            {
                $this->seed = random_bytes(SODIUM_CRYPTO_SIGN_SEEDBYTES);
            }

            public function signingKey(): array
            {
                return ['kid' => 'p27-fixture', 'key' => $this->seed];
            }

            public function publicKey(string $kid): ?string
            {
                return $kid === 'p27-fixture' ? sodium_crypto_sign_publickey(sodium_crypto_sign_seed_keypair($this->seed)) : null;
            }
        };

        return new Ed25519TokenCodec($keys, new JcsCanonicalizer(), 'flexcrm-control-plane');
    }
}
