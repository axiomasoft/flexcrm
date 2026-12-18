<?php

declare(strict_types=1);

namespace FlexCrm\Tests\CrmCore\Feature\Projects;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Wire\Signing\WireContext;
use FlexChassis\Wire\WireOperation;
use FlexChassis\Wire\WireRequest;
use FlexChassis\Wire\WireResponse;
use FlexCrm\Modules\Projects\Infrastructure\Wire\ProjectsWireAdmission;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\Group;

require_once __DIR__.'/ProjectWorkspaceTest.php';

abstract class ProjectScopeTestCase extends ProjectHttpTestCase
{
    protected function signed(array $body, string $cell = 'files', array $overrides = []): WireRequest
    {
        $protocol = $this->protocol($cell);
        $claims = $overrides + [
            'issuer_cell' => $cell, 'audience_cell' => 'crm', 'account_id' => $this->accountId, 'incarnation' => self::INCARNATION,
            'company_id' => $this->activeCompany, 'company_mode' => 'scoped', 'actor_id' => self::ACTOR,
            'active_role_id' => self::ROLE, 'active_role_slug' => 'auditor', 'org_epoch' => $this->epoch(),
            'role_revision' => $this->admin->table('access.roles')->where('id', self::ROLE)->value('role_revision'),
            'access_epoch' => $this->admin->table('access.epoch_fence')->where([
                'company_id' => $this->activeCompany, 'principal_id' => self::ACTOR, 'principal_type' => 'user',
            ])->value('access_epoch'),
            'policy_epoch' => 1, 'issued_at_unix_ms' => (int) (microtime(true) * 1000),
            'nonce' => bin2hex(random_bytes(16)), 'hop_count' => 0,
        ];

        return $protocol->request(
            new WireOperation(ProjectsWireAdmission::OPERATION, 'POST', ProjectsWireAdmission::PATH, mutation: false),
            WireContext::fromClaims($claims, $protocol->headers), UuidV7::generate(), null,
            json_encode($body, JSON_THROW_ON_ERROR), 2000, '00-'.bin2hex(random_bytes(16)).'-'.bin2hex(random_bytes(8)).'-01',
        );
    }

    protected function send(WireRequest $signed): WireResponse
    {
        $request = Request::create('https://localhost'.$signed->path, $signed->method, content: $signed->body);
        $request->headers->add($signed->headers);
        $kernel = $this->app->make(Kernel::class);
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);

        return new WireResponse($response->getStatusCode(), $response->headers->all(), (string) $response->getContent());
    }

    protected function decision(array $body, string $cell = 'files'): array
    {
        $signed = $this->signed($body, $cell);
        $response = $this->send($signed);
        self::assertSame(200, $response->status, $response->body);

        return (array) $this->protocol($cell)->verifyResponse($signed, 'crm', $response)->result->data;
    }
}

#[Group('pg-integration')]
final class ProjectWireAdmissionTest extends ProjectScopeTestCase
{
    public function test_scope_checks_signed_actor_caller_replay_epoch_and_owner_receipt(): void
    {
        $body = ['projectId' => $this->createProject()['id'], 'action' => 'project.drive.read', 'resourceId' => $this->spaces['drive']];
        self::assertSame(1, $this->work()['published']);
        $request = $this->signed($body);
        $response = $this->send($request);
        self::assertSame(200, $response->status, $response->body);
        self::assertNotSame(200, $this->send($request)->status);
        self::assertSame(403, $this->send($this->signed($body, 'feed'))->status);
        self::assertSame(403, $this->send($this->signed($body, 'files', ['role_revision' => 99999]))->status);
        self::assertSame(409, $this->send($this->signed($body + ['expectedEpoch' => 77]))->status);
        self::assertSame(404, $this->send($this->signed(['resourceId' => $this->spaces['chat']] + $body))->status);
        self::assertSame(422, $this->send($this->signed($body + ['actorId' => self::ACTOR]))->status);
    }
}
