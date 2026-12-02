<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Infrastructure;

use FlexChassis\Outbox\Contracts\DirtySetSignalInterface;
use FlexChassis\Outbox\DirtySet\PhpRedisDirtySetClient;
use FlexChassis\Outbox\DirtySet\RedisDirtySetCoordinator;
use FlexChassis\Outbox\Transport\NatsJetStreamTriggerSeam;
use FlexChassis\Outbox\Transport\NatsPublishBridgeInterface;
use FlexChassis\Outbox\Writer\AfterCommitDirtySetPublisher;
use FlexChassis\Outbox\Writer\OutboxWriter;
use FlexChassis\Runtime\FileSecrets;
use FlexCrm\Modules\Audit\Contracts\AuditAnchor;
use FlexCrm\Modules\Audit\Contracts\AuditArchiveStorage;
use FlexCrm\Modules\Audit\Contracts\AuditSubjectEncryption;
use FlexCrm\Modules\Audit\Contracts\EventPublisherPort;
use FlexCrm\Modules\Audit\Infrastructure\Security\AuditEncryptionPolicy;
use FlexCrm\Modules\Audit\Infrastructure\Security\AuditSignedGrant;
use FlexCrm\Modules\Audit\Infrastructure\Security\AuditWireAdmission;
use FlexCrm\Modules\Audit\Infrastructure\Security\PgAuditRoleProofResolver;
use FlexCrm\Modules\Audit\Infrastructure\Security\PgAuditWireAdmission;
use FlexCrm\Modules\Audit\Infrastructure\Transport\AwsAuditArchiveStorage;
use FlexCrm\Modules\Audit\Infrastructure\Transport\HttpAuditAnchor;
use FlexCrm\Modules\Audit\Infrastructure\Transport\HttpAuditSubjectEncryption;
use FlexCrm\Modules\Audit\Infrastructure\Transport\NatsJetStreamEventPublisher;
use FlexCrm\Modules\Audit\Infrastructure\Transport\PostgresOutboxEventPublisher;
use FlexChassis\Runtime\Tenancy\CellProcessScope;
use FlexChassis\Wire\Server\PgAccessEpochFence;
use FlexChassis\Wire\Signing\WireHeaderConfig;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\DatabaseManager;

final class AuditTransportBindings
{
    public static function register(Application $app): void
    {
        $app->singleton(FileSecrets::class.'@audit', static fn () =>
            new FileSecrets((string) (getenv('AUDIT_SECRET_DIR') ?: '/run/secrets/comms/audit')));
        $app->when([AuditEncryptionPolicy::class, AuditSignedGrant::class, HttpAuditAnchor::class, HttpAuditSubjectEncryption::class])
            ->needs(FileSecrets::class)
            ->give(static fn () => $app->make(FileSecrets::class.'@audit'));
        $app->bindIf(AuditWireAdmission::class, PgAuditWireAdmission::class);
        $app->bindIf(PgAuditRoleProofResolver::class, static fn (Application $app): PgAuditRoleProofResolver => new PgAuditRoleProofResolver(
            $app->make(AuditSignedGrant::class),
            $app->make(CellProcessScope::class),
            $app->make(PgAccessEpochFence::class),
            $app->make(DatabaseManager::class)->connection('pgsql'),
            $app->bound(WireHeaderConfig::class) ? $app->make(WireHeaderConfig::class) : null,
        ));
        $app->when(HttpAuditAnchor::class)->needs('$url')->give(static fn () => (string) getenv('AUDIT_ANCHOR_URL'));
        $app->when(HttpAuditSubjectEncryption::class)->needs('$url')->give(static fn () => (string) getenv('AUDIT_SUBJECT_KMS_URL'));
        $app->when(AwsAuditArchiveStorage::class)->needs('$bucket')->give(static fn () => (string) getenv('AUDIT_ARCHIVE_BUCKET'));
        $app->when(AwsAuditArchiveStorage::class)->needs('$endpoint')->give(static fn () => getenv('AUDIT_ARCHIVE_ENDPOINT') ?: null);
        $app->bindIf(AuditAnchor::class, HttpAuditAnchor::class);
        $app->bindIf(AuditArchiveStorage::class, AwsAuditArchiveStorage::class);
        $app->bindIf(AuditSubjectEncryption::class, HttpAuditSubjectEncryption::class);

        $app->singletonIf(DirtySetSignalInterface::class, static function (Application $app): DirtySetSignalInterface {
            $redis = $app->make('config')->get('database.redis.default', []);

            return new RedisDirtySetCoordinator(new PhpRedisDirtySetClient(
                (string) ($redis['host'] ?? '127.0.0.1'), (int) ($redis['port'] ?? 6379),
                $redis['password'] ?? null, (int) ($redis['database'] ?? 0),
            ));
        });
        $app->singleton(NatsJetStreamTriggerSeam::class, static function (Application $app): NatsJetStreamTriggerSeam {
            $writer = $app->make(OutboxWriter::class);
            $signal = $app->make(DirtySetSignalInterface::class);

            return new NatsJetStreamTriggerSeam(new AfterCommitDirtySetPublisher($writer, $signal), $signal,
                $writer, NatsJetStreamEventPublisher::router(), $app->make(NatsPublishBridgeInterface::class));
        });
        $app->bindIf(EventPublisherPort::class, static fn (Application $app): EventPublisherPort =>
            $app->make($app->bound(NatsPublishBridgeInterface::class) ? NatsJetStreamEventPublisher::class : PostgresOutboxEventPublisher::class));
    }
}
