<?php

declare(strict_types=1);

namespace FlexCrm\Tests\CrmCore\Feature\AccessControl;

use AzGuard\Authorization\Internal\Cache\PermissionSetCache;
use AzGuard\AzGuard;
use AzGuard\Kernel\Decision\CodeStateToken;
use AzGuard\Kernel\Identity\AccessScope;
use AzGuard\Kernel\Identity\SubjectRef;
use AzGuard\Kernel\Identity\TenantRef;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\AccessControl\Infrastructure\AzGuard\ActiveRoleCacheKeySaltProvider;
use FlexCrm\Modules\AccessControl\Infrastructure\AzGuard\Panels\CrmUserSubject;
use FlexCrm\Modules\AccessControl\Infrastructure\AzGuard\Panels\FlexCrmAccessPanelProvider;
use FlexCrm\Modules\AccessControl\Infrastructure\AzGuard\TenantDynamicConnectionResolver;
use Illuminate\Config\Repository;
use Illuminate\Database\Eloquent\Model;
use PHPUnit\Framework\Attributes\Group;

require_once __DIR__.'/AzGuardRealSpiPipelineTest.php';

final class ActiveRoleCacheSaltIsolationTest extends AccessPipelinePostgresCase
{
    #[Group('unit')]
    public function testSaltFramesEveryDimensionAndDistinguishesNullAndEmpty(): void
    {
        self::assertNotSame(ActiveRoleCacheKeySaltProvider::digest(['ab', 'c']), ActiveRoleCacheKeySaltProvider::digest(['a', 'bc']));
        self::assertNotSame(ActiveRoleCacheKeySaltProvider::digest(['company', null]), ActiveRoleCacheKeySaltProvider::digest(['company', '']));
        $dimensions = ['account', 'company', 'user', 'principal', 'role', 1, 2, 3, 4, 'agent', 'allowlist'];
        $salt = ActiveRoleCacheKeySaltProvider::digest($dimensions);
        self::assertSame(64, strlen($salt));
        foreach (array_keys($dimensions) as $key) {
            $changed = $dimensions;
            $changed[$key] = 'changed';
            self::assertNotSame($salt, ActiveRoleCacheKeySaltProvider::digest($changed));
        }
    }

    #[Group('unit')]
    public function testTheRealPermissionSetCacheKeyIncludesTheActiveRoleSalt(): void
    {
        $tenant = TenantRef::of('account', self::ACCOUNT);
        $subject = SubjectRef::of('user', self::ACTOR);
        $token = CodeStateToken::of('crm', 'test-build', hash('sha256', 'test-panel'));
        $config = new Repository();
        $key = static fn (string $role): string => PermissionSetCache::key($token, $subject, $tenant, [AccessScope::in($tenant)],
            'dynamic_roles', 'primary', 'fixture', 1, $config,
            ['salt:active_role' => ActiveRoleCacheKeySaltProvider::digest([self::ACCOUNT, self::COMPANY, $role])]);
        self::assertNotSame($key('company_admin'), $key('accountant'));
        self::assertSame($key('company_admin'), $key('company_admin'));
    }

    #[Group('pg-integration')]
    public function testWarmedAdministratorAuthorityDoesNotSurviveRoleSwitch(): void
    {
        $this->startPostgres();
        $admin = $this->seedRole('company_admin', ['crm.deal.delete' => [], 'crm.deal.view' => []]);
        $accountant = $this->seedRole('accountant', ['crm.deal.delete' => ['effect' => 'deny'], 'crm.deal.view' => ['scope' => 'department']]);
        $this->admin->table('org.org_department_members')->insert([
            'company_id' => self::COMPANY, 'department_id' => $this->departments[0], 'user_id' => self::ACTOR,
        ]);
        $this->asRole($admin, function (): void {
            for ($attempt = 0; $attempt < 2; $attempt++) {
                self::assertSame('company', $this->pipeline()->prepare('crm.deal.delete', ['id'])->dataScope);
            }
            self::assertStringNotContainsString('department_id', $this->visibilitySql());
        });
        $this->asRole($accountant, function (): void {
            try {
                $this->pipeline()->prepare('crm.deal.delete', ['id']);
                self::fail('The accountant reused the administrator grant.');
            } catch (WireError $error) {
                self::assertSame(403, $error->status);
            }
            $resource = ['company_id' => self::COMPANY, 'department_id' => $this->departments[0]];
            self::assertSame('department', $this->pipeline()->prepare('crm.deal.view', ['id'], resource: $resource)->dataScope);
            self::assertStringContainsString('"department_id" = ?', $this->visibilitySql());
        });
        $this->asRole($admin, fn () => self::assertSame($admin['id'], $this->pipeline()->prepare('crm.deal.delete', ['id'])->activeRoleId));
    }

    private function visibilitySql(): string
    {
        $db = $this->app->make(TenantDynamicConnectionResolver::class)->connection();
        $adapter = new FlexCrmAccessPanelProvider($this->app);

        return $adapter->withReadSnapshot($db, 'crm.deal.view', null, false, null, function (): string {
            $tenant = TenantRef::of('account', self::ACCOUNT);
            $panel = $this->app->make(AzGuard::class)->panel('crm')->inTenant($tenant);
            $subject = (new CrmUserSubject())->forceFill(['id' => self::ACTOR]);
            $subject->exists = true;
            $model = new class extends Model {
                protected $connection = 'tenant';
                protected $table = 'org.org_department_members';
            };

            return $panel->visibility()->visibleTo($panel->definition(), $model->newQuery(), $subject,
                'crm.deal.view', AccessScope::in($tenant))->toSql();
        });
    }
}
