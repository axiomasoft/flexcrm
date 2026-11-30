<?php

declare(strict_types=1);

use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\Repositories\PreparedBlobStore;
use Vaulter\Media\Cas\FlysystemStorageDriver;
use Vaulter\Media\Cas\Sha256ContentStore;

$graceHours = (int) env('VAULTER_GC_GRACE_HOURS', 217);
$orphanGraceHours = (int) env('VAULTER_GC_ORPHAN_GRACE_HOURS', 217);

if ($graceHours <= 216 || $orphanGraceHours <= 216) {
    throw new \InvalidArgumentException('Vault GC grace_hours and orphan_grace_hours must exceed 216h (168h PITR + 48h safety).');
}

return [
    'disk' => 'vaulter_s3',
    'dedup' => ['scope' => 'tenant'],
    'gc' => [
        'grace_hours' => $graceHours,
        'orphan_grace_hours' => $orphanGraceHours,
    ],
    'scrub' => [
        'limit' => 100,
        'max_bytes' => 536_870_912,
        'max_seconds' => 120,
    ],
    'schedule' => ['blobs_gc' => null, 'blobs_reconcile' => null],
    'content_store' => Sha256ContentStore::class,
    'storage_driver' => FlysystemStorageDriver::class,
    'blob_store' => PreparedBlobStore::class,
];
