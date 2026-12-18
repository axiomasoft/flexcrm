<?php

declare(strict_types=1);

namespace FlexCrm\Tests\CrmCore\Feature\OrgStructure;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Runtime\FileSecrets;
use FlexChassis\Runtime\Wire\MountedWireKeys;
use FlexChassis\Wire\Signing\WireContext;
use FlexChassis\Wire\Signing\WireHeaderConfig;
use FlexChassis\Wire\WireOperation;
use FlexChassis\Wire\WireOutcome;
use FlexChassis\Wire\WireProtocol;
use FlexChassis\Wire\WireResponse;
use FlexCrm\Modules\Organization\Presentation\Wire\OrgInternalWireController;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Response;

require_once __DIR__.'/OrgRestApiTest.php';

#[Group('pg-integration')]
final class RecipientWireAdmissionTest extends OrgHttpPostgresTestCase
{
    private const string PATH = '/internal/v1/org/get-user-context';

    private string $keys;

    public function test_only_scoped_messenger_can_read_an_active_recipient_through_the_tenant_kernel(): void
    {
        $this->keys = sys_get_temp_dir().'/recipient-wire-'.bin2hex(random_bytes(8));
        mkdir($this->keys, 0700);
        try {
            foreach (['crm', 'messenger', 'central', 'files'] as $cell) {
                file_put_contents($this->keys.'/'.$cell.'.json', json_encode([
                    'active' => 'current', 'keys' => ['current' => base64_encode(random_bytes(32))],
                ], JSON_THROW_ON_ERROR));
            }
            $this->app['config']->set('org_structure.wire_key_directory', $this->keys);
            self::assertTrue(OrgInternalWireController::acceptsRecipient(Request::create(self::PATH, 'POST')));
            self::assertFalse(OrgInternalWireController::acceptsInvitation(Request::create(self::PATH, 'POST')));

            [$request, $sender, $signed] = $this->signed();
            $repeat = clone $request;
            $response = $this->send($request);
            self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
            $receipt = $sender->verifyResponse($signed, 'crm', new WireResponse(
                $response->getStatusCode(), $response->headers->all(), (string) $response->getContent(),
            ));
            self::assertSame(WireOutcome::Applied, $receipt->result->outcome);
            self::assertSame('active', $receipt->result->data->status);
            self::assertSame([self::COMPANY], $receipt->result->data->company_ids);
            self::assertSame($this->claims()['org_epoch'], $receipt->result->data->org_epoch);
            self::assertSame([], $receipt->result->data->department_memberships);
            self::assertFalse(property_exists($receipt->result->data, 'email'));
            self::assertSame(409, $this->send($repeat)->getStatusCode());

            [$tampered] = $this->signed();
            $tampered->headers->set('FlexCrm-Context-Sig', 'invalid');
            self::assertSame(401, $this->send($tampered)->getStatusCode());
            foreach ([['GET', self::PATH], ['POST', self::PATH.'/'], ['POST', self::PATH.'?q=1'],
                ['POST', '/internal/v1/org/get-company-tree'], ['POST', '/internal/v1/org/accept-invitation']] as [$method, $uri]) {
                [$request] = $this->signed(method: $method, uri: $uri);
                self::assertFalse(OrgInternalWireController::acceptsRecipient($request));
                self::assertGreaterThanOrEqual(400, $this->send($request)->getStatusCode());
            }
            foreach ([
                [['issuer_cell' => 'central'], 403], [['issuer_cell' => 'files'], 403], [['audience_cell' => 'files'], 403],
                [['company_mode' => 'holding_all'], 403], [['incarnation' => UuidV7::generate()], 403],
                [['active_role_id' => UuidV7::generate()], 409], [['active_role_slug' => 'system_account_owner'], 409],
                [['role_revision' => $this->claims()['role_revision'] + 1], 409],
                [['access_epoch' => $this->claims()['access_epoch'] + 1], 409],
                [['org_epoch' => $this->claims()['org_epoch'] + 1], 409], [['policy_epoch' => 2], 409],
            ] as [$changes, $status]) {
                [$request] = $this->signed($changes);
                $response = $this->send($request);
                self::assertSame($status, $response->getStatusCode(), array_key_first($changes).' '.(string) $response->getContent());
            }
            [$request] = $this->signed(['company_id' => $this->foreignCompany]);
            self::assertGreaterThanOrEqual(400, $this->send($request)->getStatusCode());
            [$request] = $this->signed(target: $this->foreignUser);
            self::assertSame(404, $this->send($request)->getStatusCode());
            [$request] = $this->signed(expired: true);
            self::assertSame(401, $this->send($request)->getStatusCode());

            $route = 'tenant-route:v1:'.$this->accountId;
            $cache = $this->app['cache']->store('central');
            $record = $cache->get($route);
            $invalid = $record;
            $invalid['signed_route']['signature'] = str_repeat('x', 86);
            $cache->put($route, $invalid);
            [$request] = $this->signed();
            self::assertSame(503, $this->send($request)->getStatusCode());
            $cache->put($route, $record);

            $assignment = $this->admin->table('access.acc_user_role_assignments')
                ->where(['principal_id' => self::ACTOR, 'company_id' => self::COMPANY, 'role_id' => self::ROLE]);
            foreach (['expires_at', 'revoked_at'] as $column) {
                $assignment->update([$column => now()->subMinute()]);
                [$request] = $this->signed();
                self::assertSame(409, $this->send($request)->getStatusCode());
                $assignment->update([$column => null]);
            }
            [$request] = $this->signed();
            self::assertSame(200, $this->send($request)->getStatusCode());
        } finally {
            foreach (glob($this->keys.'/*.json') as $path) {
                unlink($path);
            }
            rmdir($this->keys);
        }
    }

    private function claims(): array
    {
        $fence = $this->admin->table('access.acc_epoch_fence')
            ->where(['principal_type' => 'user', 'principal_id' => self::ACTOR, 'company_id' => self::COMPANY])->first();
        return [
            'account_id' => $this->accountId, 'company_id' => self::COMPANY, 'company_mode' => 'scoped',
            'actor_id' => self::ACTOR, 'active_role_id' => self::ROLE, 'active_role_slug' => 'auditor',
            'role_revision' => (int) $this->admin->table('access.acc_roles')->where('id', self::ROLE)->value('role_revision'),
            'access_epoch' => (int) $fence->access_epoch, 'policy_epoch' => 1,
            'org_epoch' => max((int) $fence->org_scope_epoch, $this->epoch()), 'incarnation' => self::INCARNATION,
            'issuer_cell' => 'messenger', 'audience_cell' => 'crm', 'issued_at_unix_ms' => 0,
            'nonce' => str_repeat('0', 32), 'hop_count' => 0,
        ];
    }

    private function signed(array $override = [], ?string $target = null, bool $expired = false,
        string $method = 'POST', string $uri = self::PATH): array
    {
        $claims = $override + $this->claims();
        $sender = new WireProtocol(new WireHeaderConfig(
            'FlexCrm', $claims['issuer_cell'], $this->app['config']->array('wire.cells'), 'central',
            signatureSuffix: 'Context-Sig', scopeIdClaim: 'company_id', scopeModeClaim: 'company_mode',
        ), new MountedWireKeys(new FileSecrets($this->keys)), $expired ? static fn (): int => 0 : null);
        $signed = $sender->request(
            new WireOperation('crm.org.get_user_org_context', 'POST', self::PATH, mutation: false),
            WireContext::fromClaims($claims, $sender->headers), UuidV7::generate(), null,
            json_encode(['user_id' => $target ?? $this->member], JSON_THROW_ON_ERROR), 2000,
            '00-'.bin2hex(random_bytes(16)).'-'.bin2hex(random_bytes(8)).'-01',
        );
        $request = Request::create($uri, $method, content: $signed->body);
        $request->headers->add($signed->headers);

        return [$request, $sender, $signed];
    }

    private function send(Request $request): Response
    {
        $kernel = $this->app->make(Kernel::class);
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);

        return $response;
    }
}
