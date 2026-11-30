<?php

declare(strict_types=1);

namespace FlexCrm\Tests\CrmCore\Feature\AccessControl;

use FlexChassis\Outbox\Intent\UuidV7;
use FlexCrm\Modules\AccessControl\Application\ActiveRoleSwitchService;
use FlexCrm\Tests\CrmCore\Feature\OrgStructure\OrgHttpPostgresTestCase;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\Group;

require_once dirname(__DIR__).'/OrgStructure/OrgRestApiTest.php';

#[Group('pg-integration')]
final class SwitchRoleDsdAndMultiTabTest extends OrgHttpPostgresTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Route::group([], $this->app->basePath('routes/api_access.php'));
    }

    public function test_atomic_switch_fanout_stale_tab_and_revoked_selection(): void
    {
        $accountant = $this->addRole('accountant');
        $assignment = $this->assign($accountant);
        $startingEpoch = (int) $this->sessions()->value('session_epoch');
        $path = '/api/v1/auth/switch-role';
        $headers = ['Idempotency-Key' => 'accounting', 'X-FlexCrm-Active-Role' => self::ROLE, 'X-FlexCrm-Company-Id' => self::COMPANY];
        $input = ['company_id' => self::COMPANY, 'role_id' => $accountant];
        $result = self::json($this->request('POST', $path, $input, $headers), 200);
        self::assertSame($startingEpoch + 1, $result['session_epoch']);
        self::assertSame($accountant, $result['active_role_id']);
        self::assertSame($assignment, $this->sessions()->value('assignment_id'));
        self::assertSame($result, self::json($this->request('POST', $path, $input, $headers), 200));

        $audit = $this->admin->table('access.azg_audit_log')->where('type', 'role.switched')->where('subject_id', self::ACTOR);
        self::assertSame(1, $audit->count());
        $events = $this->admin->table('integration.events')->where('event_type', 'access.active_role.switched')->get();
        self::assertCount(1, $events);
        $event = $events->sole();
        self::assertSame('access:user:'.self::ACTOR, $event->stream_key);
        $payload = json_decode($event->payload_jcs, true, flags: JSON_THROW_ON_ERROR);
        self::assertEquals([
            'company_id' => self::COMPANY, 'user_id' => self::ACTOR, 'old_role_id' => self::ROLE, 'new_role_id' => $accountant,
            'role_revision' => $result['role_revision'], 'session_epoch' => $result['session_epoch'],
            'access_epoch' => (int) $this->admin->table('access.acc_epoch_fence')->where('principal_id', self::ACTOR)
                ->where('principal_type', 'user')->where('company_id', self::COMPANY)->value('access_epoch'),
        ], $payload);
        self::assertEqualsCanonicalizing(ActiveRoleSwitchService::CONSUMERS, $this->admin->table('integration.deliveries')
            ->where('event_id', $event->event_id)->pluck('consumer_name')->all());

        $stale = $this->request('GET', '/api/v1/access/roles', headers: ['X-FlexCrm-Active-Role' => self::ROLE]);
        self::assertSame('active_role_mismatch', self::json($stale, 409)['error_code']);
        $this->admin->table('access.acc_user_role_assignments')->where('id', $assignment)->update(['revoked_at' => now()]);
        $inactive = self::json($this->request('GET', '/api/v1/access/roles'), 403);
        self::assertSame('role_inactive', $inactive['error_code']);
        self::assertSame([self::ROLE], array_column($inactive['switchable_roles'], 'id'));
        self::assertSame($accountant, $this->sessions()->value('active_role_id'));
    }

    public function test_pinned_api_key_ambiguous_initial_selection_and_missing_assignment(): void
    {
        $denial = $this->request('POST', '/api/v1/auth/switch-role', principal: 'api_key');
        self::assertSame('role_switch_forbidden_for_api_key', self::json($denial, 403)['error_code']);

        $this->assign($this->addRole('accountant'));
        $this->sessions()->delete();
        $response = $this->request('GET', '/api/v1/access/roles');
        self::assertSame('active_role_selection_required', self::json($response, 409)['error_code']);

        $this->admin->table('access.acc_user_role_assignments')->where('principal_id', self::ACTOR)->delete();
        $response = $this->request('GET', '/api/v1/access/roles');
        self::assertSame('no_active_role_in_company', self::json($response, 403)['error_code']);
    }

    private function sessions(): \Illuminate\Database\Query\Builder
    {
        return $this->admin->table('access.acc_active_role_sessions')->where('principal_id', self::ACTOR)->where('channel', 'web_session');
    }

    private function addRole(string $code): string
    {
        $id = UuidV7::generate();
        $this->insertAccessRole($id, $code, []);

        return $id;
    }

    private function assign(string $role): string
    {
        $id = UuidV7::generate();
        $this->admin->table('access.acc_user_role_assignments')->insert([
            'id' => $id, 'company_id' => self::COMPANY, 'principal_type' => 'user', 'principal_id' => self::ACTOR,
            'role_id' => $role, 'is_default' => false,
        ]);

        return $id;
    }
}
