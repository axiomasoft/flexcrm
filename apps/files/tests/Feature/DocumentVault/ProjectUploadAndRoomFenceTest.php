<?php

declare(strict_types=1);

namespace FlexCrm\Tests\OfficeFiles\Feature\DocumentVault;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\FilesScope;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\Repositories\VaulterTusUploadRepository;
use Illuminate\Foundation\Auth\User;

require_once __DIR__.'/ProjectDriveScopeTest.php';

final class ProjectUploadAndRoomFenceTest extends ProjectWriteCase
{
    public function testExistingUploadAndRoomRejectLostProofAndRevokedWritesBeforePublication(): void
    {
        $this->withWorkspace(function (): void {
            $this->seedProject();
            $receipt = $this->ensure();
            $upload = UuidV7::generate();
            $this->admin->table('files.v_upload_sessions')->insert([
                'id' => UuidV7::generate(), 'tenant_id' => $this->company, 'drive_id' => $receipt->drive_id,
                'upload_id' => $upload, 'status' => 'uploading', 'protocol' => 'tus', 'created_by' => $this->actor,
                'expires_at' => now()->addHour(), 'total_size_bytes' => 12, 'received_bytes' => 12,
            ]);
            $decisions = 0;
            $projects = $this->projects(static function () use (&$decisions): array {
                ++$decisions;

                return ['writable' => false, 'aclEpoch' => 3, 'projectVersion' => 9];
            });
            $publish = static fn () => self::fail('Revoked file or document became visible.');
            $scope = $this->scope();
            $this->denied(fn () => $projects->upload($this->scope(false), $upload, $publish));
            $this->denied(fn () => $projects->room($this->scope(false), $receipt->drive_id, $receipt->root_node_id, $publish));
            self::assertSame(0, $decisions);
            $actor = (new User())->forceFill(['id' => $this->actor]);
            $this->denied(fn () => $this->app->make(VaulterTusUploadRepository::class)
                ->prepare(new FilesScope($scope), $actor, $upload, UuidV7::generate()));
            $this->denied(fn () => $projects->room($scope, $receipt->drive_id, $receipt->root_node_id, $publish));
            self::assertSame(2, $decisions);
            self::assertSame('uploading', $this->admin->table('files.v_upload_sessions')->where('upload_id', $upload)->value('status'));
            self::assertSame(2, $this->admin->table('files.v_nodes')->where('drive_id', $receipt->drive_id)->count());
        });
    }
}
