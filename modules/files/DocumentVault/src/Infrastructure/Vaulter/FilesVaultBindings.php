<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter;

use FlexCrm\Modules\DocumentVault\Contracts\BlobGcRepository;
use FlexCrm\Modules\DocumentVault\Contracts\BlobObjectDeletion;
use FlexCrm\Modules\DocumentVault\Contracts\BlobReader;
use FlexCrm\Modules\DocumentVault\Contracts\BlobUploadRepository;
use FlexCrm\Modules\DocumentVault\Contracts\ContentAddressStore;
use FlexCrm\Modules\DocumentVault\Contracts\DownloadRepository;
use FlexCrm\Modules\DocumentVault\Contracts\EncryptedObjectWriter;
use FlexCrm\Modules\DocumentVault\Contracts\StreamGrantCodec;
use FlexCrm\Modules\DocumentVault\Contracts\TusPartRepository;
use FlexCrm\Modules\DocumentVault\Contracts\TusPartStorage;
use FlexCrm\Modules\DocumentVault\Contracts\TusStaging;
use FlexCrm\Modules\DocumentVault\Contracts\TusUploadRepository;
use FlexCrm\Modules\DocumentVault\Contracts\UploadScanner;
use FlexCrm\Modules\DocumentVault\Contracts\VaultKeyManagement;
use FlexCrm\Modules\DocumentVault\Contracts\VaultScopeFactory;
use FlexCrm\Modules\DocumentVault\Contracts\WrappedKeyRepository;
use FlexCrm\Modules\DocumentVault\Infrastructure\Crypto\FlexCrmKeyManagement;
use FlexCrm\Modules\DocumentVault\Infrastructure\Crypto\LaravelStreamGrantCodec;
use FlexCrm\Modules\DocumentVault\Infrastructure\Crypto\VaultKeyRing;
use FlexCrm\Modules\DocumentVault\Infrastructure\Scanner\ScanUploadContent;
use FlexCrm\Modules\DocumentVault\Infrastructure\Storage\EncryptedBlobReader;
use FlexCrm\Modules\DocumentVault\Infrastructure\Storage\S3BlobObjectDeletion;
use FlexCrm\Modules\DocumentVault\Infrastructure\Storage\S3ConditionalPutProbe;
use FlexCrm\Modules\DocumentVault\Infrastructure\Storage\S3EncryptedObjectWriter;
use FlexCrm\Modules\DocumentVault\Infrastructure\Storage\S3TusPartStorage;
use FlexCrm\Modules\DocumentVault\Infrastructure\Storage\VaulterContentAddressStore;
use FlexCrm\Modules\DocumentVault\Infrastructure\Storage\VaultS3Configuration;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\Repositories\PgBlobGcRepository;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\Repositories\PgBlobUploadRepository;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\Repositories\PgWrappedKeyRepository;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\Repositories\VaulterDownloadRepository;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\Repositories\VaulterTusPartRepository;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\Repositories\VaulterTusUploadRepository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\DatabaseManager;
use LogicException;
use Vaulter\Media\Content\ClamAvContentScanner;
use Vaulter\Media\Contracts\Cas\ContentScanner;
use Vaulter\Media\Encryption\KeyManagementPort;
use Vaulter\Webhooks\VaulterWebhooksServiceProvider;

final class FilesVaultBindings
{
    public static function register(Application $app): void
    {
        $config = $app->make('config');
        $modules = $config->get('vaulter.modules', []);
        // The module compiler rejects overrides for packages absent from the app lockfile.
        if (!class_exists(VaulterWebhooksServiceProvider::class)) {
            unset($modules['webhooks']);
            $config->set('vaulter.modules', $modules);
        }
        $settings = $config->get('files-vaulter', []);
        $config->set('queue.connections.database.retry_after', $settings['scan_queue_retry_after'] ?? 180);
        $config->set('filesystems.disks.vaulter_s3', $settings['s3'] ?? []);

        $app->bind(BlobGcRepository::class, PgBlobGcRepository::class);
        $app->bind(BlobObjectDeletion::class, S3BlobObjectDeletion::class);
        $app->bind(BlobUploadRepository::class, PgBlobUploadRepository::class);
        $app->bind(ContentAddressStore::class, VaulterContentAddressStore::class);
        $app->bind(EncryptedObjectWriter::class, S3EncryptedObjectWriter::class);
        $app->bind(TusPartRepository::class, VaulterTusPartRepository::class);
        $app->bind(TusPartStorage::class, S3TusPartStorage::class);
        $app->bind(TusStaging::class, VaulterTusStaging::class);
        $app->bind(TusUploadRepository::class, VaulterTusUploadRepository::class);
        $app->bind(VaultTransaction::class, OfficeFilesTransactionContext::class);
        $app->bind(WrappedKeyRepository::class, PgWrappedKeyRepository::class);
        $app->bind(DownloadRepository::class, VaulterDownloadRepository::class);
        $app->bind(VaultScopeFactory::class, FilesVaultScopeFactory::class);
        $app->bind(BlobReader::class, EncryptedBlobReader::class);
        $app->bind(StreamGrantCodec::class, LaravelStreamGrantCodec::class);
        $app->singleton(S3ConditionalPutProbe::class, static fn () => VaultS3Configuration::probe($settings));
        $app->singleton(FlexCrmKeyManagement::class, static function (Application $app) use ($settings): FlexCrmKeyManagement {
            $kekDir = (string) ($settings['kek_dir'] ?? '');
            $activeKek = (string) ($settings['active_kek'] ?? '');
            $paths = $kekDir !== '' ? glob(rtrim($kekDir, '/').'/*.key') : false;
            if ($app->environment('testing') && ($paths === false || $paths === [])) {
                $testingKekId = preg_match('/\A[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}\z/', $activeKek) === 1
                    ? $activeKek
                    : '00000000-0000-4000-8000-000000000001';

                return new FlexCrmKeyManagement($testingKekId, [
                    $testingKekId => hash('sha256', 'flexcrm-files-vault-testing-kek:'.$testingKekId, true),
                ]);
            }

            return VaultKeyRing::load($kekDir, $activeKek);
        });
        $app->alias(FlexCrmKeyManagement::class, KeyManagementPort::class);
        $app->alias(FlexCrmKeyManagement::class, VaultKeyManagement::class);
        $app->singleton(ClamAvContentScanner::class, static function () use ($settings): ClamAvContentScanner {
            $endpoint = (string) ($settings['clamav_socket'] ?? '');
            if (!str_starts_with($endpoint, 'unix:///')) {
                throw new LogicException('Vault ClamAV must use a Unix-domain socket.');
            }

            return new ClamAvContentScanner($endpoint);
        });
        $app->singleton(ScanUploadContent::class, static fn (Application $app) => new ScanUploadContent(
            $app->make(ClamAvContentScanner::class), $app->make(DatabaseManager::class),
        ));
        $app->bind(ContentScanner::class, ScanUploadContent::class);
        $app->bind(UploadScanner::class, ScanUploadContent::class);
    }
}
