<?php

declare(strict_types=1);

namespace FlexCrm\Tests\CrmCore\Feature\AccessControl;

use FlexChassis\Wire\WireError;
use FlexCrm\Modules\AccessControl\Application\RoleAdministrationService;
use FlexCrm\Modules\AccessControl\Presentation\Http\Requests\AccessInput;
use FlexCrm\Modules\OrgStructure\Presentation\Http\Requests\OrgProblem;
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RoleAntiEscalationGuardTest extends TestCase
{
    private const string PERMISSION = 'org.member.view';

    public static function forbiddenTargets(): iterable
    {
        yield 'higher-ranked target' => [fn () => RoleAdministrationService::assertHierarchy(20, 10), 'hierarchy_rank_escalation_forbidden'];
        yield 'own active matrix' => [fn () => RoleAdministrationService::assertMutable(false, true, true), 'role_self_escalation_forbidden'];
        yield 'system role archive' => [fn () => RoleAdministrationService::assertMutable(true, false, false), 'system_role_immutable'];
        yield 'system role edit' => [fn () => RoleAdministrationService::assertMutable(true, false, true), 'system_role_immutable'];
    }

    #[DataProvider('forbiddenTargets')]
    public function test_forbidden_role_targets(callable $check, string $expected): void
    {
        $this->assertDenied($check, $expected);
    }

    public static function invalidDelegations(): iterable
    {
        yield 'tariff or effective permission disabled' => ['company', 'company', ['mode' => 'hidden'], [], 'permission_ceiling_exceeded'];
        yield 'target exceeds company ceiling' => ['holding_all', 'company', ['mode' => 'hidden'], [self::PERMISSION => true], 'scope_ceiling_exceeded'];
        yield 'permission exceeds company scope' => ['company', 'holding_all', ['mode' => 'hidden'], [self::PERMISSION => true], 'scope_ceiling_exceeded'];
        yield 'audit salary disclosure' => ['company', 'company', ['mode' => 'read_only'], [self::PERMISSION => true], 'field_policy_ceiling_exceeded'];
    }

    #[DataProvider('invalidDelegations')]
    public function test_delegation_ceiling(string $ceiling, string $scope, array $salary, array $licensed, string $expected): void
    {
        $actor = self::matrix('company', ['mode' => 'hidden']);
        $target = self::matrix($scope, $salary);
        $this->assertDenied(fn () => RoleAdministrationService::assertCeilings('company', $ceiling, $actor, $target, $licensed), $expected);
    }

    public function test_narrower_scope_and_hidden_field_pass(): void
    {
        RoleAdministrationService::assertHierarchy(20, 20);
        RoleAdministrationService::assertMutable(false, false, true);
        RoleAdministrationService::assertCeilings('company', 'department', self::matrix('company', ['mode' => 'hidden']),
            self::matrix('department', ['mode' => 'hidden']), [self::PERMISSION => true]);
        $this->addToAssertionCount(1);
    }

    public static function invalidMatrices(): iterable
    {
        yield 'single wildcard' => ['{"permissions":[{"permission_key":"ai.*","data_scope":"company"}]}', 'validation_failed', 422];
        yield 'recursive wildcard' => ['{"permissions":[{"permission_key":"ai.**","data_scope":"company"}]}', 'validation_failed', 422];
        yield 'duplicate JSON keys' => ['{"permissions":[],"permissions":[]}', 'invalid_json', 400];
        yield 'floating field cap' => ['{"permissions":[{"permission_key":"org.member.view","data_scope":"company","field_policy":{"fields":{"amount":{"mode":"read_write","max_write_value":1.25}}}}]}', 'invalid_json', 400];
    }

    #[DataProvider('invalidMatrices')]
    public function test_request_rejects_ambiguous_or_broad_grants(string $body, string $code, int $status): void
    {
        try {
            AccessInput::mutation(Request::create('/api/v1/access/roles/role/permissions', 'PUT', content: $body), 'permissions');
            self::fail('An invalid matrix reached role administration.');
        } catch (WireError|OrgProblem $error) {
            self::assertSame($status, $error->status);
            self::assertSame($code, $error->errorCode);
        }
    }

    private static function matrix(string $scope, array $salary): array
    {
        return [self::PERMISSION => ['effect' => 'allow', 'data_scope' => $scope, 'stage_scope' => [], 'condition' => [],
            'field_policy' => ['default_mode' => 'read_only', 'fields' => ['salary' => $salary]]]];
    }

    private function assertDenied(callable $check, string $expected): void
    {
        try {
            $check();
            self::fail('The delegated authority was exceeded.');
        } catch (WireError $error) {
            self::assertSame(403, $error->status);
            self::assertSame($expected, $error->errorCode);
        }
    }
}
