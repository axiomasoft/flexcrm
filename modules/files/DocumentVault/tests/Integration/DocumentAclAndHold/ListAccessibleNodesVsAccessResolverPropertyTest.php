<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Tests;

use FlexCrm\Files\FilesDrivePrincipal;
use FlexCrm\Modules\DocumentVault\Application\Acl\Actions\ListAccessibleNodesAction;
use FlexCrm\Modules\DocumentVault\Infrastructure\Persistence\Queries\AccessibleNodes;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\EnumeratingAzGuardPermissionDriver;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\OfficeFilesTransactionContext;
use FlexCrm\Tests\OfficeFiles\Feature\DocumentVault\WorkspaceDriveCase;
use Illuminate\Database\Connection;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Vaulter\Drive\Access\AccessResolver;
use Vaulter\Drive\Access\PermissionDriverManager;
use Vaulter\Drive\Enums\Access\Ability;
use Vaulter\Drive\Models\Node;

require_once dirname(__DIR__, 6).'/apps/files/tests/Feature/DocumentVault/WorkspaceDriveIsolationTest.php';

#[Group('live-postgres')]
final class ListAccessibleNodesVsAccessResolverPropertyTest extends WorkspaceDriveCase
{
    public function testRandomizedClosureMatchesPointAndBatchAccess(): void
    {
        $this->withWorkspace(function (): void {
            $company = $this->company;
            $department = $this->department;
            $roles = [$this->role, $this->secondRole];
            $drive = (string) Str::uuid7();
            $ids = array_map(static fn (): string => (string) Str::uuid7(), range(0, 199));
            $manager = $this->app->make(PermissionDriverManager::class);
            $driver = $manager->forProfile('company');
            self::assertInstanceOf(EnumeratingAzGuardPermissionDriver::class, $driver);
            self::assertTrue($manager->enumeratesRoleSubjects($driver));
            $tx = $this->app->make(OfficeFilesTransactionContext::class);
            $db = $this->app['db']->connection('pgsql');
            $old = null;
            $this->page($this->getPage(inspect: function (FilesDrivePrincipal $actor) use ($db, $tx, $company, $drive, $ids, $roles, $department, &$old): void {
                $scope = $actor->scope;
                $old = $actor;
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
            }));
            $ordinary = $this->assertParity($drive, $this->role);
            self::assertNotEmpty($ordinary);
            self::assertNotContains($ids[1], $ordinary);
            $this->switchRole($this->secondRole);
            self::assertContains($ids[1], $this->assertParity($drive, $this->secondRole));
            $this->page($this->getPage(role: $this->secondRole, inspect: function (FilesDrivePrincipal $actor) use ($db, $tx, $company, $drive, $ids, $old): void {
                $switched = $actor->scope;
                $list = $this->app->make(ListAccessibleNodesAction::class);
                self::assertSame([], $list->execute($old->scope, $old, $drive));
                self::assertSame([], $list->execute($switched, $old, $drive));

                $tx->run($db, $switched, static function (Connection $db) use ($company, $ids): void {
                    $db->table('files.v_nodes')->where('tenant_id', $company)->where('id', $ids[7])
                        ->update(['parent_id' => $ids[1]]);
                    $db->table('files.v_nodes')->where('tenant_id', $company)->where('id', $ids[1])
                        ->update(['inherit_grants' => true]);
                    $db->table('files.v_nodes')->where('tenant_id', $company)->where('id', $ids[20])
                        ->update(['inherit_grants' => false]);
                });
            }));
            $expected = $this->assertParity($drive, $this->secondRole);
            $this->page($this->getPage(role: $this->secondRole, inspect: function (FilesDrivePrincipal $actor) use ($db, $tx, $drive, $ids, $expected): void {
                $switched = $actor->scope;
                $list = $this->app->make(ListAccessibleNodesAction::class);
                self::assertSame(array_slice($expected, 0, 2), $list->execute($switched, $actor, $drive, limit: 2));
                self::assertSame(array_slice($expected, 2), $list->execute($switched, $actor, $drive, $expected[1], 500));
                // No model, including one claiming break-glass, can borrow the signed actor's authority.
                $model = (new class extends User {
                    public function can($abilities, $arguments = []): bool
                    {
                        return $abilities === 'office_files.compliance.break_glass';
                    }
                })->setKeyType('string')->forceFill(['id' => $this->actor]);
                self::assertSame([], $list->execute($switched, $model, $drive));
                $tx->run($db, $switched, function () use ($model, $ids): void {
                    $resolver = $this->app->make(AccessResolver::class);
                    $node = Node::query()->findOrFail($ids[0]);
                    self::assertFalse($resolver->can($model, Ability::View, $node));
                    self::assertFalse($resolver->evaluateMany($model, [$node])[$ids[0]]->allows(Ability::View));
                });
            }));

            // Establish the whole authorized set with explicit reader grants. The SQL
            // optimization must yield exactly that set without a break-glass grant.
            $this->admin->table('files.v_node_grants')->insert(array_map(fn (string $node): array => [
                'tenant_id' => $company, 'id' => (string) Str::uuid7(), 'node_id' => $node, 'subject_type' => 'org_user',
                'subject_id' => $this->actor, 'role_key' => 'reader', 'role_version' => 1, 'scope' => 'subtree',
            ], $ids));
            $all = $this->assertParity($drive, $this->secondRole, audit: true);
            self::assertCount(200, $all);
            self::assertEqualsCanonicalizing($ids, $all);
            $this->page($this->getPage(role: $this->secondRole, inspect: function (FilesDrivePrincipal $actor) use ($db, $tx, $company, $drive, $all): void {
                $tx->run($db, $actor->scope, function (Connection $db) use ($actor, $company, $drive, $all): void {
                    $actor->assertCurrent($db);
                    $nodes = $this->app->make(AccessibleNodes::class);
                    self::assertSame($all, $nodes->listIds($db, $company, $drive, [], true, null, 500));
                    self::assertSame(array_slice($all, 0, 3), $nodes->listIds($db, $company, $drive, [], true, null, 3));
                    self::assertSame(array_slice($all, 3), $nodes->listIds($db, $company, $drive, [], true, $all[2], 500));
                    $actor->assertCurrent($db);
                });
            }));
            $this->admin->table('files.v_drives')->where('id', $drive)->update(['owner_id' => $this->parent]);
            $this->page($this->getPage(role: $this->secondRole, inspect: function (FilesDrivePrincipal $actor) use ($db, $tx, $drive, $ids): void {
                self::assertSame([], $this->app->make(ListAccessibleNodesAction::class)->execute($actor->scope, $actor, $drive));
                $tx->run($db, $actor->scope, function () use ($actor, $ids): void {
                    $resolver = $this->app->make(AccessResolver::class);
                    $node = Node::query()->findOrFail($ids[0]);
                    self::assertFalse($resolver->can($actor, Ability::View, $node));
                    self::assertFalse($resolver->evaluateMany($actor, [$node])[$ids[0]]->allows(Ability::View));
                });
            }));
        });
    }

    /** @return list<string> */
    private function assertParity(string $drive, string $role, bool $audit = false): array
    {
        $point = $batch = [];
        $sql = null;
        // Renew the short-lived signed admission between batches instead of extending its deadline.
        foreach (range(0, 199, 40) as $offset) {
            $this->page($this->getPage(role: $role, inspect: function (FilesDrivePrincipal $actor) use ($drive, $audit, $offset, &$point, &$batch, &$sql): void {
                $scope = $actor->scope;
                $ids = $this->app->make(ListAccessibleNodesAction::class)->execute($scope, $actor, $drive, limit: 500);
                $sql ??= $ids;
                self::assertSame($sql, $ids);
                $this->app->make(OfficeFilesTransactionContext::class)->run($this->app['db']->connection('pgsql'), $scope,
                    function (Connection $db) use ($actor, $drive, $audit, $offset, &$point, &$batch): void {
                        $resolver = $this->app->make(AccessResolver::class);
                        $nodes = Node::query()->where('tenant_id', $actor->scope->scopeId)->where('drive_id', $drive)
                            ->orderBy('id')->offset($offset)->limit(40)->get();
                        self::assertCount(40, $nodes);
                        $many = $resolver->evaluateMany($actor, $nodes);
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
                        $actor->assertCurrent($db);
                    });
            }));
        }
        self::assertSame($point, $sql);
        self::assertSame($point, $batch);

        return $sql;
    }
}
