<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Tests\Integration;

use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Outbox\Intent\UuidV7;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\AccessControl\Contracts\AccessPipelinePort;
use FlexCrm\Modules\AccessControl\Contracts\PreparedAuthorization;
use FlexCrm\Modules\AccessControl\Contracts\ResolvedFieldPolicy;
use FlexCrm\Modules\Tasks\Infrastructure\Panels\FlexCrmSavedViewAdapter;
use FlexCrm\Modules\Tasks\Infrastructure\Panels\Repositories\PgSavedViewRepository;
use Packman\Context\Data\ScopeRef;
use Packman\Data\Laravel\JsonDocuments;
use Packman\Panels\SavedViews\Contracts\ViewSchemaProvider;
use Packman\Panels\SavedViews\Data\SaveViewInput;
use Packman\Panels\SavedViews\Data\ViewContext;
use Packman\Panels\SavedViews\Data\ViewSchema;
use Packman\Panels\SavedViews\Data\ViewScope;
use Packman\Panels\SavedViews\Internal\ViewConfigValidator;
use PHPUnit\Framework\Attributes\Group;

require_once __DIR__.'/WakeupAndSavedViewsPostgresTestCase.php';

#[Group('WakeupAndSavedViews')]
final class SavedViewsWorkspaceRlsAndPreTxMutationTest extends WakeupAndSavedViewsPostgresTestCase
{
    public function testRlsSeparatesCompaniesAndKeepsPrivateViewsPrivate(): void
    {
        $adapter = $this->adapter($this->manager());
        $private = $adapter->save($this->context(), $this->input($this->actor));
        $shared = $adapter->save($this->context(), $this->input(null));
        self::assertSame($this->company, $private->scope->workspaceId);
        $visible = fn ($db): array => $db->table('tasks.sys_saved_views')->whereIn('id', [$private->id, $shared->id])
            ->orderBy('id')->pluck('id')->all();
        self::assertSame([], $this->tenantTx($this->runtime, $visible, company: UuidV7::generate()));
        self::assertSame([$shared->id], $this->tenantTx($this->runtime, $visible, actor: UuidV7::generate()));
    }

    public function testSharedDeleteAndSetDefaultAuthorizeAtTx0(): void
    {
        $adapter = $this->adapter($this->manager(expectedCalls: 4));
        $first = $adapter->save($this->context(), $this->input(null));
        $second = $adapter->save($this->context(), $this->input(null));
        self::assertTrue($first->isDefault);
        self::assertFalse($second->isDefault);
        self::assertTrue($adapter->setDefault($this->context(), $second->id)->isDefault);
        $adapter->delete($this->context(), $second->id);
        $remaining = $adapter->viewsFor($this->context(), new ViewScope('tsk.task', $this->company, null, null));
        self::assertCount(1, $remaining);
        self::assertSame($first->id, $remaining[0]->id);
        self::assertTrue($remaining[0]->isDefault);
    }

    public function testSharedMutationDenialLeavesTheViewIntact(): void
    {
        $view = $this->adapter($this->manager())->save($this->context(), $this->input(null));
        $authority = $this->createMock(AccessPipelinePort::class);
        $authority->expects(self::exactly(2))->method('prepare')->willReturnCallback(function (string $permission): never {
            self::assertSame('core.view.manage_shared', $permission);
            self::assertSame(0, $this->runtime->transactionLevel());

            throw new WireError('authorization_denied', 403, 'The requested operation is unavailable.');
        });
        $authority->expects(self::never())->method('execute');
        $adapter = $this->adapter($authority);
        foreach ([$adapter->setDefault(...), $adapter->delete(...)] as $mutation) {
            try {
                $mutation($this->context(), $view->id);
                self::fail('Expected shared view authorization to reject the mutation.');
            } catch (WireError $error) {
                self::assertSame(403, $error->status);
            }
        }
        self::assertCount(1, $adapter->viewsFor($this->context(), $view->scope));
    }

    private function adapter(AccessPipelinePort $authority): FlexCrmSavedViewAdapter
    {
        $database = $this->createStub(ScopedDatabasePort::class);
        $database->method('run')->willReturnCallback(fn (callable $fn): mixed => $this->tenantTx($this->runtime, $fn));
        $database->method('connection')->willReturn($this->runtime);
        $database->method('scope')->willReturn($this->scope());
        $database->method('isActive')->willReturnCallback(fn (): bool => $this->runtime->transactionLevel() > 0);
        $schema = $this->createStub(ViewSchemaProvider::class);
        $schema->method('schema')->willReturn(new ViewSchema('test/1', 'tsk.task', []));

        return new FlexCrmSavedViewAdapter($database, $authority, new PgSavedViewRepository(), $schema, new ViewConfigValidator());
    }

    private function manager(?int $expectedCalls = null): AccessPipelinePort
    {
        $authority = $this->createMock(AccessPipelinePort::class);
        $authority->expects($expectedCalls === null ? self::once() : self::exactly($expectedCalls))
            ->method('prepare')->willReturnCallback(function (string $permission): PreparedAuthorization {
                self::assertSame('core.view.manage_shared', $permission);
                self::assertSame(0, $this->runtime->transactionLevel());

                return new PreparedAuthorization($this->runtime, $this->account, $this->company, $this->actor, 'user',
                    $this->actor, $this->roleId, 'owner', $this->actor, $this->roleId, 1, 1, 1, 1, 1, 1, $permission,
                    ResolvedFieldPolicy::resolve([], []), mutation: true);
            });
        $authority->method('execute')->willReturnCallback(fn (PreparedAuthorization $grant, callable $fn): mixed =>
            $this->tenantTx($this->runtime, $fn));

        return $authority;
    }

    private function context(): ViewContext
    {
        return new ViewContext(new ScopeRef($this->account), 'user', $this->actor);
    }

    private function input(?string $owner): SaveViewInput
    {
        return new SaveViewInput(null, '0', new ViewScope('tsk.task', null, $owner === null ? null : 'user', $owner),
            'table', ['en' => 'Tasks'], JsonDocuments::capture(['version' => 'saved-view/1']));
    }
}
