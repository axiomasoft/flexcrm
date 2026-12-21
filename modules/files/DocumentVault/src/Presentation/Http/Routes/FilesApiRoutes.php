<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Presentation\Http\Routes;

use FlexCrm\Modules\DocumentVault\Infrastructure\Providers\DocumentVaultEndpointCatalog;
use FlexCrm\Modules\DocumentVault\Presentation\Http\Controllers\CreateFilesDriveController;
use FlexCrm\Modules\DocumentVault\Presentation\Http\Controllers\CreateFilesNodeController;
use FlexCrm\Modules\DocumentVault\Presentation\Http\Controllers\FilesDriveIndexController;
use FlexCrm\Modules\DocumentVault\Presentation\Http\Controllers\FilesNodeIndexController;
use FlexCrm\Modules\DocumentVault\Presentation\Http\Controllers\LegalHoldController;
use FlexCrm\Modules\DocumentVault\Presentation\Http\Controllers\NodeCapabilitiesController;
use FlexCrm\Modules\DocumentVault\Presentation\Http\Controllers\RevokeNodeGrantController;
use FlexCrm\Modules\DocumentVault\Presentation\Http\Middleware\FilesHttpBoundary;
use Illuminate\Routing\Router;
use Vaulter\Drive\Http\Controllers\Access\CreateGrantController;
use Vaulter\Drive\Http\Controllers\Access\RestrictInheritanceController;
use Vaulter\Drive\Http\Controllers\Drives\DeleteDriveController;
use Vaulter\Drive\Http\Controllers\Drives\ShowDriveController;
use Vaulter\Drive\Http\Controllers\Files\DeleteFileRevisionController;
use Vaulter\Drive\Http\Controllers\Nodes\ShowNodeController;
use Vaulter\Drive\Http\Controllers\Nodes\UpdateNodeController;
use Vaulter\Drive\Http\Controllers\Trash\PurgeNodeController;
use Vaulter\Drive\Http\Controllers\Trash\TrashNodeController;
use Vaulter\Http\Middleware\ReadIdempotencyKey;

final class FilesApiRoutes
{
    public static function register(Router $router): void
    {
        $router->prefix('api/v1')->name('files.v1.')
            ->middleware(['api', FilesHttpBoundary::class, 'auth', RequireIdleFilesRequest::class])
            ->group(static function (Router $router): void {
                DocumentVaultEndpointCatalog::registerApiUploadRoutes($router, app());
                $router->post('legal-holds', [LegalHoldController::class, 'store'])->name('legal-holds.store');

                self::registerDrives($router);
                $router->middleware(RunFilesDriveOperation::class)->group(self::registerNodeOperations(...));
            });
    }

    private static function registerDrives(Router $router): void
    {
        $router->get('drives', FilesDriveIndexController::class)
            ->middleware(RunFilesDriveOperation::class.':office_files.company_drive.read')->name('drives.index');
        $router->post('drives', CreateFilesDriveController::class)
            ->middleware([RunFilesDriveOperation::class.':office_files.company_drive.write', ReadIdempotencyKey::class])->name('drives.store');
        $router->get('drives/{drive}', ShowDriveController::class)->whereUuid('drive')
            ->middleware(RequireCompanyDriveCapability::class.':office_files.company_drive.read')->name('drives.show');
        $router->delete('drives/{drive}', DeleteDriveController::class)->whereUuid('drive')
            ->middleware([RequireCompanyDriveCapability::class.':office_files.company_drive.manage', ReadIdempotencyKey::class])
            ->name('drives.delete');
    }

    private static function registerNodeOperations(Router $router): void
    {
        $router->delete('files/nodes/{node}', PurgeNodeController::class)->whereUuid('node')
            ->middleware(ReadIdempotencyKey::class)->name('nodes.purge');
        $router->delete('files/{node}/revisions/{revision}', DeleteFileRevisionController::class)->whereUuid(['node', 'revision'])
            ->middleware(ReadIdempotencyKey::class)->name('revisions.delete');
        $router->get('files/{node}/capabilities', NodeCapabilitiesController::class)->whereUuid('node')->name('nodes.capabilities');
        $router->put('files/{node}/grants', CreateGrantController::class)->whereUuid('node')
            ->middleware(ReadIdempotencyKey::class)->name('grants.store');
        $router->delete('files/{node}/grants', RevokeNodeGrantController::class)->whereUuid('node')
            ->middleware(ReadIdempotencyKey::class)->name('grants.delete');
        $router->post('files/{node}/restrict-inheritance', RestrictInheritanceController::class)->whereUuid('node')
            ->middleware(ReadIdempotencyKey::class)->name('nodes.restrict-inheritance');

        $router->post('files/nodes/folders', [CreateFilesNodeController::class, 'folder'])
            ->middleware(ReadIdempotencyKey::class)->name('folders.store');
        $router->post('files/nodes/documents', [CreateFilesNodeController::class, 'document'])
            ->middleware(ReadIdempotencyKey::class)->name('documents.store');

        foreach (['folders' => 'folder', 'files' => 'file', 'documents' => 'document'] as $plural => $kind) {
            $uri = 'files/nodes/'.$plural;
            $router->get($uri, FilesNodeIndexController::class)->defaults('kind', $kind)->name($plural.'.index');
            $router->middleware(RequireFilesNodeKind::class.':'.$kind)->group(static function (Router $router) use ($uri, $plural): void {
                $router->get($uri.'/{node}', ShowNodeController::class)->whereUuid('node')->name($plural.'.show');
                $router->patch($uri.'/{node}', UpdateNodeController::class)->whereUuid('node')
                    ->middleware(ReadIdempotencyKey::class)->name($plural.'.update');
                $router->delete($uri.'/{node}', TrashNodeController::class)->whereUuid('node')
                    ->middleware(ReadIdempotencyKey::class)->name($plural.'.trash');
            });
        }
    }
}
