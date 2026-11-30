<?php

declare(strict_types=1);

namespace FlexCrm\Tests\CrmCore\Feature\AccessControl;

use FlexChassis\Wire\Signing\WireHeaderConfig;
use FlexChassis\Wire\Tests\Support\WireFixture;
use FlexChassis\Wire\WireOperation;
use FlexChassis\Wire\WireProtocol;
use FlexCrm\Modules\OrgStructure\Presentation\Http\Requests\OrgAccessProof;
use FlexCrm\Tests\CrmCore\Feature\OrgStructure\OrgHttpPostgresTestCase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\Group;

require_once dirname(__DIR__).'/OrgStructure/OrgRestApiTest.php';

#[Group('pg-integration')]
final class AccessInternalWireLatencyTest extends OrgHttpPostgresTestCase
{
    private WireFixture $keys;

    protected function setUp(): void
    {
        parent::setUp();
        $this->keys = new WireFixture();
        $this->app->instance(WireProtocol::class, new WireProtocol(new WireHeaderConfig('FlexCrm', 'crm-core', signatureSuffix: 'Context-Sig'), $this->keys));
        Route::group([], $this->app->basePath('routes/wire_access.php'));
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
                $response = $this->dispatch($request, $this->tenantSelection(self::ACTOR, self::COMPANY));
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
        $response = $this->dispatch($request, $this->tenantSelection(self::ACTOR, self::COMPANY));
        self::assertContains($response->getStatusCode(), [401, 403]);
    }

    private function signedRequest(string $slug, array $body): Request
    {
        $session = $this->admin->table('access.acc_active_role_sessions')->where('principal_id', self::ACTOR)->first();
        $access = (int) $this->admin->table('access.acc_epoch_fence')->where('principal_type', 'user')->where('principal_id', self::ACTOR)
            ->where('company_id', self::COMPANY)->value('access_epoch');
        $org = $this->epoch();
        $context = $this->keys->context(['active_role_slug' => 'auditor', 'role_revision' => (int) $session->bound_role_revision,
            'policy_epoch' => 1, 'access_epoch' => $access, 'org_epoch' => $org]);
        $operation = new WireOperation('crm-core.access.'.$slug, 'POST', '/internal/v1/access/'.$slug, mutation: false);
        $protocol = new WireProtocol(new WireHeaderConfig('FlexCrm', 'office-files', signatureSuffix: 'Context-Sig'), $this->keys);
        $signed = $protocol->request($operation, $context, WireFixture::OPERATION_ID, null, json_encode($body, JSON_THROW_ON_ERROR),
            500, WireFixture::TRACE);
        $request = Request::create($signed->path, $signed->method, content: $signed->body);
        $request->headers->add($signed->headers);
        $request->attributes->set(OrgAccessProof::class, new OrgAccessProof(
            self::ACCOUNT, self::COMPANY, self::ACTOR, self::ROLE, 'spa', self::ACTOR, $access, 1, $org,
            ['org.company.view'], sessionEpoch: (int) $session->session_epoch,
            roleRevision: (int) $session->bound_role_revision, sessionKey: $session->session_key,
        ));

        return $request;
    }
}
