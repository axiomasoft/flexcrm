<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Infrastructure\Media;

use FlexChassis\Runtime\ConnectionHygiene;
use FlexChassis\Runtime\FileSecrets;
use FlexChassis\Runtime\QueueRegistry;
use FlexCrm\Modules\Messenger\Application\Ports\AttachmentRepository;
use FlexCrm\Modules\Messenger\Application\Ports\ContentAddressedStorage;
use FlexCrm\Modules\Messenger\Application\Ports\MalwareScanner;
use FlexCrm\Modules\Messenger\Application\Ports\UploadSessions;
use FlexCrm\Modules\Messenger\Application\Ports\VoiceWaveforms;
use FlexCrm\Modules\Messenger\Application\Ports\VaulterMediaAuthority;
use FlexCrm\Modules\Messenger\Infrastructure\Queue\QueuedVoiceWaveforms;
use FlexCrm\Modules\Messenger\Infrastructure\Queue\VoiceWaveformJob;
use FlexCrm\Modules\Messenger\Infrastructure\Repositories\PgAttachmentRepository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\DatabaseManager;

final class AttachmentBindings
{
    public static function register(Application $app): void
    {
        $app->singleton(AttachmentRepository::class, PgAttachmentRepository::class);
        $app->singleton(VoiceWaveforms::class, QueuedVoiceWaveforms::class);
        $app->bindIf(VaulterMediaAuthority::class, WireVaulterMediaAuthority::class);
        $app->singleton(MalwareScanner::class, static fn (Application $app) => new ClamAvScanner(
            (string) (getenv('COMMS_CLAMAV_ENDPOINT') ?: 'unix:///run/clamav/clamd.sock'),
            $app->make(ConnectionHygiene::class),
        ));
        $app->singleton(ContentAddressedStorage::class, static fn (Application $app) => new S3ConditionalStorage(
            (string) getenv('COMMS_CAS_ORIGIN'),
            $app->make(ConnectionHygiene::class),
        ));
        $app->singleton(S3VoiceReader::class, static fn (Application $app) => new S3VoiceReader(
            (string) getenv('COMMS_CAS_ORIGIN'),
            (string) (getenv('COMMS_CAS_REGION') ?: 'us-east-1'),
            new FileSecrets((string) (getenv('COMMS_CAS_KEY_DIR') ?: '/run/secrets/comms/cas')),
            $app->make(ConnectionHygiene::class),
        ));
        $app->singleton(MessengerWireClient::class, static fn (Application $app) => MessengerWireClient::fromEnvironment(
            $app->make(DatabaseManager::class),
        ));
        $app->singleton(UploadSessions::class, WireUploadSessions::class);
    }

    public static function registerQueue(QueueRegistry $queue, Application $app): void
    {
        $queue->register(VoiceWaveformJob::TYPE, static fn (array $payload) => $app->make(VoiceWaveformJob::class)->handle($payload));
    }
}
