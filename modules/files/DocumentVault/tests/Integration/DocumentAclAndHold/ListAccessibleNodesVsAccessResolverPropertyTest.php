<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Tests;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Testing\ServiceComponentTestCase;
use FlexCrm\Modules\DocumentVault\Application\Acl\Actions\ListAccessibleNodesAction;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\EnumeratingAzGuardPermissionDriver;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\OfficeFilesTransactionContext;
use Illuminate\Database\Connection;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Str;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Vaulter\Drive\Access\AccessResolver;
use Vaulter\Drive\Access\PermissionDriverManager;
use Vaulter\Drive\Enums\Access\Ability;
use Vaulter\Drive\Models\Node;

#[Group('live-postgres')]
final class ListAccessibleNodesVsAccessResolverPropertyTest extends ServiceComponentTestCase
{
    public function testRandomizedClosureMatchesPointAndBatchAccess(): void
    {
        $company = (string) Str::uuid7();
        $user = (string) Str::uuid7();
        $roles = [(string) Str::uuid7(), (string) Str::uuid7()];
        $drive = (string) Str::uuid7();
        $ids = array_map(static fn (): string => (string) Str::uuid7(), range(0, 199));
        $scope = self::scope($company, $user, $roles[0]);
        $actor = (new class extends User {
            public bool $auditor = false;

            public function getMorphClass(): string
            {
                return 'org_user';
            }

            public function can($abilities, $arguments = []): bool
            {
                return $abilities === 'office_files.documents.create'
                    || ($this->auditor && $abilities === 'office_files.compliance.break_glass');
            }
        })->setKeyType('string')->forceFill(['id' => $user]);

        $manager = $this->app->make(PermissionDriverManager::class);
        $driver = $manager->forProfile('company');
        self::assertInstanceOf(EnumeratingAzGuardPermissionDriver::class, $driver);
        self::assertTrue($manager->enumeratesRoleSubjects($driver));
        $department = (string) Str::uuid7();
        $this->directory($company, $user, $roles, $department, create: true);
        $tx = $this->app->make(OfficeFilesTransactionContext::class);
        $db = $this->runtimeConnection();
        try {
            $tx->run($db, $scope, function (Connection $db) use ($company, $drive, $ids, $roles, $department): void {
                $random = new Randomizer(new Mt19937(520052));
                $tenant = ['tenant_id' => $company];
                $db->table('files.v_drives')->insert($tenant + [
                    'id' => $drive, 'profile' => 'company', 'owner_id' => $company, 'owner_type' => 'org_company',
                    'name' => 'ACL property fixture', 'root_node_id' => $ids[0], 'status' => 'active',
                ]);
                foreach ($ids as $i => $id) {
                    $parent = $i === 0 ? null : $ids[$random->getInt(0, $i - 1)];
                    $db->table('files.v_nodes')->insert($tenant + [
                        'id' => $id, 'drive_id' => $drive, 'parent_id' => $parent,
                        'kind' => 'folder', 'profile' => 'company', 'name' => 'folder-'.$i,
                        'name_key' => 'folder-'.$i, 'inherit_grants' => $i !== 1 && $random->getInt(0, 4) !== 0,
                    ]);
                }
                foreach ([
                    [$ids[0], 'org_company', $company], [$ids[1], 'acc_role', $roles[1]], [$ids[20], 'org_department', $department],
                ] as [$node, $type, $subject]) {
                    $db->table('files.v_node_grants')->insert($tenant + [
                        'id' => (string) Str::uuid7(), 'node_id' => $node, 'subject_type' => $type, 'subject_id' => $subject,
                        'role_key' => 'reader', 'role_version' => 1, 'scope' => 'subtree',
                    ]);
                }
            });

            $ordinary = $this->assertParity($db, $tx, $scope, $drive, $actor);
            self::assertNotEmpty($ordinary);
            self::assertNotContains($ids[1], $ordinary);
            $switched = self::scope($company, $user, $roles[1]);
            self::assertContains($ids[1], $this->assertParity($db, $tx, $switched, $drive, $actor));

            $tx->run($db, $switched, static function (Connection $db) use ($company, $ids): void {
                $db->table('files.v_nodes')->where('tenant_id', $company)->where('id', $ids[7])
                    ->update(['parent_id' => $ids[1]]);
                $db->table('files.v_nodes')->where('tenant_id', $company)->where('id', $ids[1])
                    ->update(['inherit_grants' => true]);
                $db->table('files.v_nodes')->where('tenant_id', $company)->where('id', $ids[20])
                    ->update(['inherit_grants' => false]);
            });
            $this->assertParity($db, $tx, $switched, $drive, $actor);
            $actor->auditor = true;
            self::assertCount(200, $this->assertParity($db, $tx, $scope, $drive, $actor, audit: true));
        } finally {
            try {
                $tx->run($db, $scope, static function (Connection $db) use ($company, $drive): void {
                    $db->table('files.v_drives')->where('tenant_id', $company)->where('id', $drive)->delete();
                });
            } finally {
                $this->directory($company, $user, $roles, $department, create: false);
            }
        }
    }

    /** @return list<string> */
    private function assertParity(Connection $db, OfficeFilesTransactionContext $tx, ScopeContext $scope, string $drive, User $actor, bool $audit = false): array
    {
        $sql = $this->app->make(ListAccessibleNodesAction::class)->execute($scope, $actor, $drive, limit: 500);
        [$point, $batch] = $tx->run($db, $scope, function () use ($scope, $drive, $actor, $audit): array {
            $resolver = $this->app->make(AccessResolver::class);
            $nodes = Node::query()->where('tenant_id', $scope->scopeId)->where('drive_id', $drive)->orderBy('id')->get();
            $many = $resolver->evaluateMany($actor, $nodes);
            $point = $batch = [];
            foreach ($nodes as $node) {
                if ($resolver->can($actor, Ability::View, $node)) {
                    $point[] = (string) $node->id;
                }
                if ($many[$node->id]->allows(Ability::View)) {
                    $batch[] = (string) $node->id;
                }
                if ($audit) {
                    self::assertFalse($resolver->can($actor, Ability::Delete, $node));
                    self::assertFalse($many[$node->id]->allows(Ability::Delete));
                }
            }

            return [$point, $batch];
        });
        self::assertSame($point, $sql);
        self::assertSame($point, $batch);

        return $sql;
    }

    private static function scope(string $company, string $user, string $role): ScopeContext
    {
        $fixture = FilesTestScope::forCompany($company, $role);

        return new ScopeContext(
            $fixture->gucPrefix, $fixture->accountId, $fixture->incarnation, $company, $fixture->scopeMode,
            [$company], $user, $role, $fixture->searchPath, scopeGucNoun: 'company', binding: $fixture->binding,
        );
    }

    /** @param list<string> $roles */
    private function directory(string $company, string $user, array $roles, string $department, bool $create): void
    {
        $dsn = getenv('FILES_RLS_TEST_DSN') ?: throw new \RuntimeException('An isolated PG 19 test DSN is required.');
        $password = getenv('FILES_WORKER_TEST_PASSWORD') ?: throw new \RuntimeException('A test worker credential is required.');
        $db = new PDO($dsn, 'office_files_worker', $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        self::assertSame('office_files_worker', $db->query('SELECT current_user')->fetchColumn());
        self::assertFalse($db->query('SELECT rolsuper OR rolbypassrls FROM pg_roles WHERE rolname = current_user')->fetchColumn());
        $db->beginTransaction();
        try {
            $db->prepare("SELECT set_config('flexcrm.company_id', ?, true), set_config('flexcrm.visible_company_ids', ?, true)")
                ->execute([$company, '{'.$company.'}']);
            if ($create) {
                $db->prepare('INSERT INTO files.ref_org_companies (company_id, id, synced_at) VALUES (?, ?, now())')->execute([$company, $company]);
                $db->prepare('INSERT INTO files.ref_org_users (company_id, id, synced_at) VALUES (?, ?, now())')->execute([$company, $user]);
                $role = $db->prepare("INSERT INTO files.ref_acc_roles VALUES (?, ?, 'fixture', now())");
                foreach ($roles as $id) {
                    $role->execute([$company, $id]);
                }
                $child = (string) Str::uuid7();
                $db->prepare("INSERT INTO files.ref_org_departments VALUES (?, ?, 'org'::ext.ltree, now()), (?, ?, 'org.child'::ext.ltree, now())")
                    ->execute([$company, $department, $company, $child]);
                $db->prepare("INSERT INTO files.ref_org_members VALUES (?, ?, ?, 'member', true, true, now())")
                    ->execute([$company, $user, $child]);
            } else {
                foreach (['ref_org_members', 'ref_org_departments', 'ref_acc_roles', 'ref_org_users', 'ref_org_companies'] as $table) {
                    $db->prepare("DELETE FROM files.$table WHERE company_id = ?")->execute([$company]);
                }
            }
            $db->commit();
        } finally {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
        }
    }
}
