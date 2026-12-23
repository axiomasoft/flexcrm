<?php

declare(strict_types=1);

use FlexCrm\Files\FilesDriveAdmission;
use FlexCrm\Files\FilesDrivePrincipal;

require_once __DIR__.'/../../bootstrap/FilesDrivePrincipal.php';
require_once __DIR__.'/../../bootstrap/FilesDriveAdmission.php';

test('files drive admission separates merge status read from preview and commit writes', function (): void {
    $planId = '01950000-0000-7000-8000-000000000001';

    expect(FilesDriveAdmission::capability('GET', "/api/v1/files/merge/plans/{$planId}"))
        ->toBe(FilesDrivePrincipal::READ)
        ->and(FilesDriveAdmission::capability('POST', '/api/v1/files/merge/preview'))
        ->toBe(FilesDrivePrincipal::WRITE)
        ->and(FilesDriveAdmission::capability('POST', "/api/v1/files/merge/plans/{$planId}/commit"))
        ->toBe(FilesDrivePrincipal::WRITE);
});

test('merge cannot acknowledge a write without an installed sync owner', function (): void {
    $app = new Illuminate\Foundation\Application();
    $app->instance('config', new Illuminate\Config\Repository(['files-vaulter' => ['merge' => ['enabled' => true]]]));
    $adapter = new FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\OfficeMergeAdapter($app);
    $request = Illuminate\Http\Request::create('/api/v1/files/merge/plans/p/commit', 'POST');
    $response = $adapter->dispatch($request, 'commit', 'p');
    expect($response->getStatusCode())->toBe(503)
        ->and($response->getData(true))->toBe(['error_code' => 'merge_adapter_unavailable']);
});
