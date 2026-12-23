<?php

declare(strict_types=1);

use FlexCrm\Files\FilesDriveAdmission;
use FlexCrm\Files\FilesDrivePrincipal;

test('files drive admission separates merge status read from preview and commit writes', function (): void {
    $planId = '01950000-0000-7000-8000-000000000001';

    expect(FilesDriveAdmission::capability('GET', "/api/v1/files/merge/plans/{$planId}"))
        ->toBe(FilesDrivePrincipal::READ)
        ->and(FilesDriveAdmission::capability('POST', '/api/v1/files/merge/preview'))
        ->toBe(FilesDrivePrincipal::WRITE)
        ->and(FilesDriveAdmission::capability('POST', "/api/v1/files/merge/plans/{$planId}/commit"))
        ->toBe(FilesDrivePrincipal::WRITE);
});
