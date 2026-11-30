<?php

declare(strict_types=1);

namespace FlexCrm\Tests\CrmCore\Feature\AccessControl;

use FlexCrm\Modules\AccessControl\Application\AccessExplainService;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;

require_once __DIR__.'/RoleAntiEscalationGuardTest.php';

#[Group('pg-integration')]
final class AccessExplainAndAuditTest extends AccessHttpPostgresTestCase
{
    private const string EXPLAIN = '/api/v1/access/explain';

    public function test_explain_reports_decision_stages_and_effective_permissions(): void
    {
        $this->controlPlane(static fn (): array => throw new \LogicException('Unplanned identity Wire lookup.'));
        $this->putGrant(self::ROLE, 'org.member.view', ['field_policy' => [
            'default_mode' => 'read_only', 'fields' => ['employee' => ['mode' => 'read_only'], 'employee.salary' => ['mode' => 'hidden']],
        ]]);
        $this->putGrant(self::ROLE, 'ai.agent.view');

        $this->assertStage(self::json($this->accessRequest('GET', self::EXPLAIN.'?capability=ai.agent.view'), 200),
            'Tariff', 'tariff_feature_disabled');
        $this->assertStage(self::json($this->accessRequest('GET', self::EXPLAIN.'?capability=org.member.view',
            headers: ['X-FlexCrm-Active-Role' => $this->foreignCompany]), 409), 'ActiveRole', 'active_role_mismatch');
        $this->assertStage(self::json($this->accessRequest('GET', self::EXPLAIN.'?capability=org.company.edit',
            extraPermissions: ['org.company.edit']), 200), 'RBAC', 'rbac_denied');
        $this->assertStage(self::json($this->accessRequest('GET', self::EXPLAIN.'?capability=org.member.view&field=employee.salary'), 200),
            'FLS', 'fls_denied');

        $visible = self::EXPLAIN.'?capability=org.member.view&resource_type=org_user&resource_id='.$this->member;
        $trace = self::json($this->accessRequest('GET', $visible), 200);
        self::assertTrue($trace['allowed']);
        self::assertSame(array_fill(0, 6, 'passed'), array_column($trace['trace'], 'status'));
        $this->assertStage(self::json($this->accessRequest('GET', str_replace($this->member, $this->foreignUser, $visible)), 200),
            'RLS', 'rls_denied');
        $this->admin->table('access.acc_resource_acls')->insert([
            'company_id' => self::COMPANY, 'resource_type' => 'org_user', 'resource_id' => $this->member,
            'subject_type' => 'user', 'subject_id' => $this->member, 'access_level' => 'read', 'granted_by' => self::ACTOR,
        ]);
        $this->assertStage(self::json($this->accessRequest('GET', $visible), 200), 'ACL', 'acl_denied');

        $effective = self::json($this->accessRequest('GET', '/api/v1/access/effective-permissions'), 200);
        self::assertSame('company', $effective['permissions']['org.member.view']['data_scope']);
        self::assertArrayNotHasKey('ai.agent.view', $effective['permissions']);
        self::assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', $effective['ui_capabilities_hash']);
    }

    public function test_audit_paginates_by_id_and_excludes_other_companies_and_private_fields(): void
    {
        $this->putGrant(self::ROLE, 'audit.log.view');
        $first = $this->auditRow(self::COMPANY);
        $second = $this->auditRow(self::COMPANY);
        $this->auditRow($this->foreignCompany);
        $this->auditRow(null);
        $endpoint = '/api/v1/access/audit?limit=1';

        $page = self::json($this->accessRequest('GET', $endpoint), 200);
        self::assertSame([$second], array_column($page['data'], 'id'));
        self::assertSame($second, $page['next_cursor']);
        self::assertArrayNotHasKey('payload', $page['data'][0]);
        $page = self::json($this->accessRequest('GET', $endpoint.'&cursor='.$page['next_cursor']), 200);
        self::assertSame([$first], array_column($page['data'], 'id'));
        self::assertNull($page['next_cursor']);
        $this->accessProblem($this->accessRequest('GET', $endpoint.'&cursor=9223372036854775808'), 400, 'invalid_cursor');
    }

    private function assertStage(array $body, string $stage, string $reason): void
    {
        self::assertFalse($body['allowed']);
        self::assertSame($reason, $body['deny_reason']);
        self::assertSame(AccessExplainService::STAGES, array_column($body['trace'], 'stage'));
        $failed = array_search($stage, AccessExplainService::STAGES, true);
        foreach ($body['trace'] as $index => $entry) {
            self::assertSame($index < $failed ? 'passed' : ($index === $failed ? 'denied' : 'skipped'), $entry['status']);
            self::assertSame($index === $failed ? $reason : null, $entry['deny_reason']);
        }
    }

    private function auditRow(?string $company): string
    {
        return (string) $this->admin->table('access.azg_audit_log')->insertGetId([
            'event_id' => (string) Str::ulid(), 'correlation_id' => (string) Str::ulid(),
            'type' => 'role.switched', 'panel' => 'crm', 'tenant_key' => 'account:'.self::ACCOUNT,
            'tenant_type' => 'account', 'tenant_id' => self::ACCOUNT, 'subject_type' => 'user',
            'subject_id' => self::ACTOR, 'actor_type' => 'user', 'actor_id' => self::ACTOR,
            'payload' => json_encode(['company_id' => $company, 'private' => 'command receipt'], JSON_THROW_ON_ERROR),
            'occurred_at' => '2026-11-30 20:00:00',
        ]);
    }
}
