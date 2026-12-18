<?php

declare(strict_types=1);

namespace FlexCrm\Tests\OfficeFiles\Feature\DocumentVault;

use Closure;
use FlexChassis\Kernel\Database\TenantSqlTransaction;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Scope\SchemaSearchPath;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Kernel\Scope\TenantBindingExpectation;
use FlexChassis\Runtime\PostgresIdentity;
use FlexChassis\Wire\Client\WireTransportInterface;
use FlexChassis\Wire\Server\WireCall;
use FlexChassis\Wire\WireOperation;
use FlexChassis\Wire\WireProtocol;
use FlexChassis\Wire\WireRequest;
use FlexChassis\Wire\WireResponse;
use FlexChassis\Wire\WireResult;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\OfficeFilesTransactionContext;
use FlexCrm\Modules\DocumentVault\Infrastructure\Wire\ReadProjectWriteScopeClient;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

require_once __DIR__.'/ProjectWireAdmissionTest.php';

abstract class ProjectWriteCase extends ProjectFilesCase
{
    protected function scope(bool $includeProof = true): ScopeContext
    {
        $binding = $this->fixture['binding'];
        $versions = [];
        foreach ($this->versions as $name => $epoch) {
            $versions['flexcrm.'.$name] = (string) $epoch;
        }

        return new ScopeContext(
            'flexcrm', $binding['account_id'], $binding['incarnation'], $this->company, ScopeMode::Scoped, [$this->company],
            $this->actor, $this->role, SchemaSearchPath::from(['files', 'ext']), $includeProof ? $versions : [],
            'company_admin', 'company', binding: new TenantBindingExpectation(
                $binding['resource_ref'], $binding['incarnation'], $binding['recovery_generation'],
            ),
        );
    }

    protected function projects(Closure $decision): ReadProjectWriteScopeClient
    {
        [$sender] = $this->signed();
        $app = $this->app;
        $peer = new class($sender, $decision, $app['db']->connection('pgsql')) implements WireTransportInterface {
            public function __construct(private WireProtocol $sender, private Closure $decision, private Connection $runtime) {}

            public function send(WireRequest $request, string $audienceCell, int $timeoutMs): WireResponse
            {
                if ($audienceCell !== 'crm' || $this->runtime->transactionLevel() !== 0 || $timeoutMs < 1) {
                    throw new \RuntimeException();
                }
                $operation = new WireOperation('projects.workspace.read_write_scope', 'POST',
                    '/internal/v1/projects/read-write-scope', mutation: false);
                $call = $this->sender->verifyRequest($request, $operation);
                $body = ($this->decision)($call);

                return $this->sender->response($call, WireResult::applied((object) $body));
            }
        };
        $app->instance(WireTransportInterface::class, $peer);
        $app->forgetInstance(ReadProjectWriteScopeClient::class);

        return $app->make(ReadProjectWriteScopeClient::class);
    }

    protected function denied(Closure $operation): void
    {
        try {
            $operation();
            self::fail('A project publication ran without a fresh, matching grant.');
        } catch (AccessDeniedHttpException) {
            self::assertSame(0, $this->app['db']->connection('pgsql')->transactionLevel());
        }
    }
}

final class ProjectDriveScopeTest extends ProjectWriteCase
{
    public function testBothCommitOrdersAndLocalNodeGrant(): void
    {
        $this->withWorkspace(function (): void {
            $this->seedProject();
            $receipt = $this->ensure();
            $drive = $receipt->drive_id;
            $node = $receipt->root_node_id;
            $scope = $this->scope();
            $this->admin->statement('GRANT CONNECT ON DATABASE "'.$this->fixture['database'].'" TO office_files_worker');
            $this->app['config']->set('database.connections.project_worker', [
                'username' => 'office_files_worker', 'password' => getenv('FLEXCRM_DB_PASSWORD_OFFICE_FILES_WORKER'),
            ] + $this->app['config']->get('database.connections.pgsql'));
            $worker = $this->app['db']->connection('project_worker');
            PostgresIdentity::verify($worker->getPdo(), $worker->getDatabaseName(), 'office_files_worker', restricted: true);
            $advance = static function (int $epoch) use ($worker, $scope, $drive): int {
                return TenantSqlTransaction::run($worker, OfficeFilesTransactionContext::forCompany($scope),
                    static function (Connection $db) use ($scope, $drive, $epoch): int {
                        $query = $db->table('files.v_drives')->where('tenant_id', $scope->scopeId)->where('id', $drive);
                        (clone $query)->lock('for update nowait')->first();

                        return $query->update(['acl_sync_epoch' => $epoch]);
                    });
            };
            $phase = 0;
            $calls = [];
            $projects = $this->projects(function (WireCall $call) use (&$calls, &$phase, $advance): array {
                $calls[] = [$call->context->actorId, $call->context->scopeId, $call->payload()->resourceId,
                    $call->payload()->projectId, $call->payload()->action];
                if ($phase === 1) {
                    $advance(8);
                }

                return ['writable' => $phase !== 0, 'aclEpoch' => $phase <= 1 ? 7 : 8, 'projectVersion' => 15];
            });
            $writes = 0;
            $publish = static function () use (&$writes): void {
                ++$writes;
            };
            $this->denied(fn () => $projects->room($scope, $drive, $node, $publish));
            $phase = 1;
            $this->denied(fn () => $projects->room($scope, $drive, $node, $publish));
            self::assertSame(0, $writes);
            self::assertSame(8, $this->admin->table('files.v_drives')->where('id', $drive)->value('acl_sync_epoch'));
            self::assertSame([$this->actor, $this->company, $drive, $this->project, 'project.drive.write'], $calls[0]);
            $phase = 2;
            $projects->room($scope, $drive, $node, static function (Connection $db) use ($advance, $publish): void {
                self::assertSame(1, $db->transactionLevel());
                try {
                    $advance(9);
                    self::fail('Fence acknowledged before the writer committed.');
                } catch (QueryException $busy) {
                    self::assertSame('55P03', $busy->errorInfo[0]);
                }
                $publish();
            });
            self::assertSame(1, $writes);
            $this->admin->table('files.v_node_grants')->where('node_id', $node)->delete();
            $this->denied(fn () => $projects->room($scope, $drive, $node, $publish));
            self::assertSame(1, $writes);
            self::assertSame(1, $advance(9));
            self::assertCount(4, $calls);
        });
    }

    public function testPreexistingOwnerBindingKeepsItsConfirmedIdsAndNoAlternativeSeedIsAdmitted(): void
    {
        $this->withWorkspace(function (): void {
            $this->seedProject();
            [$drive, $root] = $this->drive('Прежний проект', 'crm-entity', 'projects.project', $this->project);
            $this->admin->table('files.v_node_grants')->where('node_id', $root)->update(['role_key' => 'writer']);
            $this->ensure(['profile' => 'project_drive'], 403);
            $receipt = $this->ensure();
            self::assertSame($drive, $receipt->drive_id);
            self::assertSame($root, $receipt->root_node_id);
            $this->admin->table('files.v_nodes')->where('id', $root)->update(['trashed_at' => now()]);
            $this->ensure(status: 403);
            self::assertSame(1, $this->admin->table('files.v_drives')->where('owner_id', $this->project)->count());
            $this->key = UuidV7::generate();
            $personal = $this->ensure(['profile' => 'personal_drive', 'entity_type' => 'org.user', 'entity_id' => $this->actor]);
            self::assertNotSame($drive, $personal->drive_id);
        });
    }
}
