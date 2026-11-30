<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Storage;

use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

final class VaultS3Configuration
{
    /** @param array<string, mixed> $settings */
    public static function probe(array $settings): S3ConditionalPutProbe
    {
        if (!in_array($settings['s3_backend'] ?? null, ['seaweedfs', 'ceph_rgw', 'ru_s3_yandex_vk_selectel'], true)) {
            throw new RuntimeException('VAULTER_S3_BACKEND must identify an approved Vault S3 backend.');
        }
        foreach (['bucket', 'region', 'endpoint'] as $required) {
            if (!is_string($settings['s3'][$required] ?? null) || trim($settings['s3'][$required]) === '') {
                throw new RuntimeException('Vault S3 bucket, region and endpoint must be configured.');
            }
        }
        $disk = Storage::disk('vaulter_s3');
        if (!$disk instanceof AwsS3V3Adapter) {
            throw new RuntimeException('Vault storage requires the S3 Flysystem adapter.');
        }

        return new S3ConditionalPutProbe($disk->getClient(), $settings['s3']['bucket'], $disk->path(''));
    }
}
