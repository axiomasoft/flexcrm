<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Spreadsheets\Infrastructure\Vaulter;

use Closure;
use FlexCrm\Files\FilesDrivePrincipal;
use FlexCrm\Modules\DocumentVault\Infrastructure\Wire\ReadProjectWriteScopeClient;
use FlexCrm\Modules\Spreadsheets\Application\Dtos\SheetExecutionScope;
use FlexCrm\Modules\Spreadsheets\Domain\Command\SheetPermissionFence;
use FlexCrm\Modules\Spreadsheets\Domain\Shared\IdleTransaction;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Connection;
use Illuminate\Http\Request;
use Vaulter\Documents\DocumentsManager;
use Vaulter\Drive\Access\OperationGuard;
use Vaulter\Drive\Enums\Access\Ability;
use Vaulter\Drive\Models\Node;
use Vaulter\Drive\Operations\DriveContext;
use Vaulter\Sheets\Contracts\WorkbookRecoveryContext;
use Vaulter\Sheets\Types\SpreadsheetDocumentType;

/** Queue rows carry no authority. Only the authenticated Files retry can restore a command. */
final readonly class FilesWorkbookRecoveryContext implements WorkbookRecoveryContext
{
    public function __construct(private Application $app) {}

    public function run(string $tenant, string $scope, string $actorType, string $actorId, string $node, Closure $operation): void
    {
        if (!$this->app->bound(SheetExecutionScope::class) || !$this->app->bound('request')) {
            return;
        }
        $request = $this->app->make('request');
        $execution = $this->app->make(SheetExecutionScope::class);
        $context = $execution->driveContext;
        if (!$request instanceof Request || !$request->isMethod('POST')
            || $request->getPathInfo() !== '/api/v1/sheets/'.$node.'/commands'
            || $request->attributes->get(SheetExecutionScope::class) !== $execution
            || !$context instanceof DriveContext || $actorType !== 'org_user') {
            return;
        }
        $actor = $request->attributes->get(FilesDrivePrincipal::class);
        $target = new FilesSheetTarget($context, $node);
        if (!$actor instanceof FilesDrivePrincipal || $actor !== $request->user()
            || !$actor->can(FilesDrivePrincipal::WRITE) || $actor->seatPoolEpoch === null
            || $actor->scope !== $execution->scope || !$actor->scope->verifyBinding || $actor->scope->binding === null
            || $tenant !== $actor->scope->scopeId || $actorId !== $actor->scope->actorId
            || $target->actorType() !== $actorType || $target->actorId() !== $actorId
            || $target->tenantId() !== $tenant || $scope !== 'drive:'.$target->driveId()) {
            return;
        }
        $pv = $request->json('pv');
        if (!is_array($pv) || count($pv) !== 4) {
            return;
        }
        foreach (['global', 'drive', 'node', 'subject'] as $name) {
            if (!is_int($pv[$name] ?? null) || $pv[$name] < 0) {
                return;
            }
        }

        $idle = $this->app->make(IdleTransaction::class);
        $idle->assertIdle();
        $allowed = $this->app->make(ReadProjectWriteScopeClient::class)->room(
            $actor->scope, $target->driveId(), $node, function (Connection $db) use ($actor, $context, $target, $node, $pv): bool {
                $actor->assertCurrent($db);
                $model = Node::on('pgsql')->useWritePdo()->where('drive_id', $target->driveId())->find($node);
                if ($model === null || $this->app->make(DocumentsManager::class)->forContext($context)->metadata($node)->type !== SpreadsheetDocumentType::KEY) {
                    return false;
                }
                $this->app->make(OperationGuard::class)->authorize($context, Ability::Edit, $model);
                $this->app->make(SheetPermissionFence::class)->assertCurrent(new FilesSheetScope($actor->scope), $target, $pv);
                $actor->assertCurrent($db);

                return true;
            },
        );
        $idle->assertIdle();
        if ($allowed === true && $actor->can(FilesDrivePrincipal::WRITE)) {
            $operation($context);
        }
    }
}
