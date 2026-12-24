<?php

declare(strict_types=1);

namespace FlexCrm\Tests\CrmCore\Feature\AccessControl;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Runtime\Http\ContextRequestBoundaryMiddleware;
use FlexChassis\Wire\Signing\InMemoryRingNonceStore;
use FlexChassis\Wire\Signing\WireContext;
use FlexChassis\Wire\Signing\WireHeaderConfig;
use FlexChassis\Wire\Tests\Support\WireFixture;
use FlexChassis\Wire\WireOperation;
use FlexChassis\Wire\WireProtocol;
use FlexCrm\Modules\Access\Infrastructure\Wire\AccessWireAdmissionFailure;
use FlexCrm\Modules\Access\Presentation\Wire\AccessInternalWireController;
use FlexCrm\Tests\CrmCore\Feature\OrgStructure\OrgHttpPostgresTestCase;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Response;
use Tenant\Laravel\Http\ContextRequestBoundary;

require_once dirname(__DIR__).'/OrgStructure/OrgRestApiTest.php';

#[Group('pg-integration')]
final class AccessInternalWireLatencyTest extends OrgHttpPostgresTestCase
{
    private WireFixture $keys;

    protected function setUp(): void
    {
        parent::setUp();
        $this->keys = new WireFixture();
        $this->app->instance(WireProtocol::class, new WireProtocol(
            self::headers('crm'), $this->keys, nonceStore: new InMemoryRingNonceStore(),
        ));
        $kernel = $this->app->make(Kernel::class);
        $kernel->setGlobalMiddleware(array_values(array_diff($kernel->getGlobalMiddleware(), [ContextRequestBoundaryMiddleware::class])));
    }

    public function test_signed_evaluation_and_200_item_batch_meet_p99_and_reject_tampering(): void
    {
        $check = ['capability' => 'org.company.view', 'resource_type' => 'org_company', 'resource_id' => self::COMPANY];
        $denied = array_replace($check, ['capability' => 'org.company.create']);
        $items = [];
        for ($i = 0; $i < 200; $i++) {
            $items[] = ['ref_id' => (string) $i] + ($i % 2 === 0 ? $check : $denied);
        }
        foreach (['evaluate' => $check, 'check_batch' => ['checks' => $items]] as $slug => $payload) {
            $samples = [];
            for ($i = 0; $i < 100; $i++) {
                $request = $this->signedRequest($slug, $payload);
                $started = hrtime(true);
                $response = $this->dispatchSigned($request);
                $samples[] = hrtime(true) - $started;
                $data = self::json($response, 200)['data'];
                if ($slug === 'evaluate') {
                    self::assertTrue($data['allowed']);
                    self::assertNull($data['deny_reason']);
                } else {
                    self::assertCount(200, $data['results']);
                    self::assertTrue($data['results'][0]['allowed']);
                    self::assertFalse($data['results'][1]['allowed']);
                    self::assertMatchesRegularExpression('/\A[a-z][a-z0-9_]*\z/', $data['results'][1]['deny_reason']);
                }
            }
            sort($samples, SORT_NUMERIC);
            self::assertLessThanOrEqual(150_000_000, $samples[98], $slug.' p99 (ns)');
        }

        $request = $this->signedRequest('evaluate', $check);
        $request->headers->set('FlexCrm-Signature', 'v1;kid=active;sig='.str_repeat('0', 64));
        $response = $this->dispatchSigned($request);
        self::assertSame('invalid_signature', self::json($response, 401)['error_code']);

        $request = $this->signedRequest('evaluate', $check);
        self::json($this->dispatchSigned($request), 200);
        self::assertSame('wire_replay_detected', self::json($this->dispatchSigned($request), 409)['problem']['error_code']);

        $duplicate = ['ref_id' => 'same'] + $check;
        $response = $this->sendSigned('check_batch', ['checks' => [$duplicate, $duplicate]]);
        self::assertSame('validation_failed', self::json($response, 422)['problem']['error_code']);
    }

    public function test_snapshot_projects_active_company_acl_and_rejects_an_invalidated_session(): void
    {
        $pipeline = UuidV7::generate();
        $stage = UuidV7::generate();
        $entity = UuidV7::generate();
        $this->admin->table('sales.pipelines')->insert([
            'id' => $pipeline, 'company_id' => self::COMPANY, 'entity_type' => 'deal', 'code' => 'main', 'name' => 'Main',
        ]);
        $this->admin->table('sales.stages')->insert([
            'id' => $stage, 'company_id' => self::COMPANY, 'pipeline_id' => $pipeline, 'code' => 'first', 'name' => 'First',
            'semantics' => 'open', 'win_probability' => 10, 'default_forecast_category' => 'pipeline',
        ]);
        $this->admin->table('sales.deals')->insert([
            'id' => $entity, 'company_id' => self::COMPANY, 'pipeline_id' => $pipeline,
            'stage_id' => $stage, 'title' => 'ACL fixture', 'owner_id' => self::ACTOR,
        ]);
        $record = ['resource_type' => 'crm_deal', 'resource_id' => $entity, 'granted_by' => self::ACTOR];
        $acl = $this->admin->table('access.acc_resource_acls');
        $acl->insert($record + ['company_id' => self::COMPANY, 'subject_type' => 'role', 'subject_id' => self::ROLE, 'access_level' => 'write']);
        $acl->insert($record + ['company_id' => self::COMPANY, 'subject_type' => 'user', 'subject_id' => self::ACTOR, 'access_level' => 'read',
            'expires_at' => '2000-01-01']);
        $acl->insert($record + ['company_id' => $this->foreignCompany, 'subject_type' => 'user',
            'subject_id' => $this->foreignUser, 'access_level' => 'owner']);
        $payload = ['entity_type' => 'crm_deal', 'entity_id' => $entity];
        $response = $this->sendSigned('fetch-entity-snapshot', $payload);
        $data = self::json($response, 200)['data'];
        self::assertGreaterThan(0, $data['entity_acl_epoch']);
        self::assertSame([['subject_type' => 'role', 'subject_id' => self::ROLE, 'role_key' => 'writer']], $data['entries']);
        $acl->where('company_id', self::COMPANY)->where('resource_id', $entity)->delete();
        $empty = self::json($this->sendSigned('fetch-entity-snapshot', $payload), 200)['data'];
        self::assertGreaterThan($data['entity_acl_epoch'], $empty['entity_acl_epoch']);
        self::assertSame([], $empty['entries']);

        $stale = $this->signedRequest('fetch-entity-snapshot', $payload);
        $this->admin->table('access.acc_active_role_sessions')->where('principal_id', self::ACTOR)
            ->update(['invalidated_at' => now(), 'invalidation_reason' => 'admin_force_logout']);
        $response = $this->dispatchSigned($stale);
        self::assertSame('access_active_role_mismatch', self::json($response, 403)['problem']['error_code']);
    }

    public function test_department_tree_and_acl_subjects_gate_read_and_write_capabilities(): void
    {
        [$root, $child] = $this->departments;
        $department = $this->admin->table('org.org_departments')->where('id', $root)->first(['path']);
        $childLabel = $this->admin->table('org.org_departments')->where('id', $child)->value('label');
        $this->admin->table('org.org_departments')->where('id', $child)->update(['parent_id' => $root, 'path' => $department->path.'.'.$childLabel]);
        $this->admin->table('org.org_department_members')->insert([
            'company_id' => self::COMPANY, 'department_id' => $root, 'user_id' => self::ACTOR, 'role' => 'head',
        ]);
        $this->admin->table('access.acc_role_permissions')->where('role_id', self::ROLE)
            ->where('permission_key', 'org.department.view')->update(['data_scope' => 'department_tree']);
        $this->admin->table('access.acc_role_permissions')->insert([
            ['account_id' => self::ACCOUNT, 'role_id' => self::ROLE, 'company_id' => self::COMPANY, 'permission_key' => 'org.department.edit', 'effect' => 'allow',
                'module_key' => 'org', 'entity_key' => 'department', 'action' => 'edit', 'data_scope' => 'department_tree'],
            ['account_id' => self::ACCOUNT, 'role_id' => self::ROLE, 'company_id' => self::COMPANY, 'permission_key' => 'crm.deal.view', 'effect' => 'allow',
                'module_key' => 'crm', 'entity_key' => 'deal', 'action' => 'view', 'data_scope' => 'company'],
        ]);
        // The grants changed after sign-in. Rebind the fixture to the resulting revision.
        $this->admin->table('access.acc_active_role_sessions')->where('principal_id', self::ACTOR)
            ->update(['bound_role_revision' => $this->admin->table('access.acc_roles')->where('id', self::ROLE)->value('role_revision')]);
        $group = UuidV7::generate();
        $view = ['capability' => 'org.department.view', 'resource_type' => 'org_department', 'resource_id' => $child];
        $edit = array_replace($view, ['capability' => 'org.department.edit']);
        $acl = $this->admin->table('access.acc_resource_acls');
        $acl->insert([
            ['company_id' => self::COMPANY, 'resource_type' => 'org_department', 'resource_id' => $child,
                'subject_type' => 'department', 'subject_id' => $root, 'access_level' => 'read', 'granted_by' => self::ACTOR],
            ['company_id' => self::COMPANY, 'resource_type' => 'org_department', 'resource_id' => $child,
                'subject_type' => 'group', 'subject_id' => $group, 'access_level' => 'write', 'granted_by' => self::ACTOR],
        ]);
        $viewData = self::json($this->sendSigned('evaluate', $view), 200)['data'];
        self::assertTrue($viewData['allowed'], json_encode($viewData, JSON_THROW_ON_ERROR));
        self::assertSame('department_tree', $viewData['effective_scope']);
        self::assertSame('acl_denied', self::json($this->sendSigned('evaluate', $edit), 200)['data']['deny_reason']);
        $this->admin->table('access.acc_node_ancestors')->insert([
            'company_id' => self::COMPANY, 'resource_type' => 'group_membership', 'ancestor_id' => $group,
            'descendant_id' => self::ACTOR, 'depth' => 1,
        ]);
        self::assertTrue(self::json($this->sendSigned('evaluate', $edit), 200)['data']['allowed']);

        $missing = ['capability' => 'crm.deal.view', 'resource_type' => 'crm_deal', 'resource_id' => UuidV7::generate()];
        self::assertSame('rls_denied', self::json($this->sendSigned('evaluate', $missing), 200)['data']['deny_reason']);
    }

    private function sendSigned(string $slug, array $body): Response
    {
        return $this->dispatchSigned($this->signedRequest($slug, $body));
    }

    private function dispatchSigned(Request $request): Response
    {
        try {
            return $this->app->make(ContextRequestBoundary::class)->handle($request, $this->app->make(Kernel::class));
        } catch (AccessWireAdmissionFailure $error) {
            return $error->render();
        }
    }

    private static function headers(string $cell): WireHeaderConfig
    {
        return new WireHeaderConfig('FlexCrm', $cell, ['central', 'crm', 'files', 'messenger', 'feed', 'ai'], 'central',
            signatureSuffix: 'Context-Sig', scopeIdClaim: 'company_id', scopeModeClaim: 'company_mode');
    }

    private function signedRequest(string $slug, array $body): Request
    {
        $revision = (int) $this->admin->table('access.acc_roles')->where('id', self::ROLE)->value('role_revision');
        $access = (int) $this->admin->table('access.acc_epoch_fence')->where('principal_type', 'user')->where('principal_id', self::ACTOR)
            ->where('company_id', self::COMPANY)->value('access_epoch');
        $org = $this->epoch();
        $headers = self::headers('files');
        $context = WireContext::fromClaims(array_replace($this->keys->context()->claims($headers), [
            'issuer_cell' => 'files', 'audience_cell' => 'crm', 'account_id' => self::ACCOUNT,
            'company_id' => self::COMPANY, 'actor_id' => self::ACTOR, 'incarnation' => self::INCARNATION,
            'active_role_id' => self::ROLE, 'active_role_slug' => 'auditor', 'role_revision' => $revision,
            'policy_epoch' => 1, 'access_epoch' => $access, 'org_epoch' => $org,
        ]), $headers);
        $operation = new WireOperation('crm.access.'.AccessInternalWireController::ROUTES[$slug], 'POST', '/internal/v1/access/'.$slug, mutation: false);
        $protocol = new WireProtocol($headers, $this->keys);
        $signed = $protocol->request($operation, $context, WireFixture::OPERATION_ID, null, json_encode($body, JSON_THROW_ON_ERROR),
            500, WireFixture::TRACE);
        $request = Request::create($signed->path, $signed->method, content: $signed->body);
        $request->headers->add($signed->headers);

        return $request;
    }
}
