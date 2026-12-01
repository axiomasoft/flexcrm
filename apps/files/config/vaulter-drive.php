<?php

declare(strict_types=1);

use FlexCrm\Modules\DocumentVault\Infrastructure\Scanner\ScanUploadContent;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\RequireVerifiedDeletionCustody;

return [
    'scan' => [
        'mode' => 'all_content',
        'required' => true,
        'scanner' => ScanUploadContent::class,
        'scanner_key' => 'clamav',
        'scanner_version' => '1.5.5',
        'policy_version' => 'flexcrm-av-v1',
    ],
    'deletion' => ['guard' => RequireVerifiedDeletionCustody::class],
    'features' => ['share_links' => false, 'public_listing' => false],
    // Vaulter ContentDelivery also rejects encryption_key_id even in direct_signed mode.
    // chk_v_blobs_key_pair requires the key ID whenever wrapped_dek is present.
    'downloads' => ['delivery_mode' => 'strict', 'direct_ttl_seconds' => 60],
    'uploads' => [
        'max_file_size' => 5_368_709_120,
        'resumable' => ['enabled' => true, 'chunk_size' => 8_388_608],
    ],
];
