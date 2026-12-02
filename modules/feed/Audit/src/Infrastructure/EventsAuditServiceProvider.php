<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Infrastructure;

use FlexChassis\Runtime\FileSecrets;
use FlexChassis\Runtime\Tenancy\CellProcessScope;
use FlexCrm\Modules\Audit\Application\Actions\AppendAuditRecordAction;
use FlexCrm\Modules\Audit\Application\Actions\AppendEncryptedAuditRecordAction;
use FlexCrm\Modules\Audit\Application\Ports\AuditArchiveCopy;
use FlexCrm\Modules\Audit\Application\Ports\AuditArchives;
use FlexCrm\Modules\Audit\Application\Ports\AuditEncryptionIntents;
use FlexCrm\Modules\Audit\Application\Ports\AuditLogRepository;
use FlexCrm\Modules\Audit\Application\Ports\AuditOutboxCarrier;
use FlexCrm\Modules\Audit\Application\Ports\AuditOutboxLoad;
use FlexCrm\Modules\Audit\Application\Ports\AuditPartitions;
use FlexCrm\Modules\Audit\Application\Ports\AuditSeals;
use FlexCrm\Modules\Audit\Application\Ports\AuditTransportState;
use FlexCrm\Modules\Audit\Contracts\AuditJsonCanonicalizer;
use FlexCrm\Modules\Audit\Contracts\AuditSigner;
use FlexCrm\Modules\Audit\Infrastructure\Repositories\PgAuditArchiveCopy;
use FlexCrm\Modules\Audit\Infrastructure\Repositories\PgAuditArchives;
use FlexCrm\Modules\Audit\Infrastructure\Repositories\PgAuditEncryptionIntents;
use FlexCrm\Modules\Audit\Infrastructure\Repositories\PgAuditLog;
use FlexCrm\Modules\Audit\Infrastructure\Repositories\PgAuditOutboxCarrier;
use FlexCrm\Modules\Audit\Infrastructure\Repositories\PgAuditOutboxLoad;
use FlexCrm\Modules\Audit\Infrastructure\Repositories\PgAuditPartitions;
use FlexCrm\Modules\Audit\Infrastructure\Repositories\PgAuditSeals;
use FlexCrm\Modules\Audit\Infrastructure\Repositories\PgAuditTransportState;
use FlexCrm\Modules\Audit\Domain\AuditScope;
use FlexCrm\Modules\Audit\Infrastructure\Security\AuditNetworkFingerprint;
use FlexCrm\Modules\Audit\Infrastructure\Security\AuditEncryptionPolicy;
use FlexCrm\Modules\Audit\Infrastructure\Security\JcsAuditCanonicalizer;
use FlexCrm\Modules\Audit\Infrastructure\Security\SodiumAuditSigner;
use FlexCrm\Modules\Audit\Infrastructure\Transport\AuditIngestor;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Connection;
use Illuminate\Foundation\Application as LaravelApplication;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;

final class EventsAuditServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        AuditTransportBindings::register($this->app);
        foreach ([
            AuditJsonCanonicalizer::class => JcsAuditCanonicalizer::class,
            AuditOutboxLoad::class => PgAuditOutboxLoad::class,
            AuditLogRepository::class => PgAuditLog::class,
            AuditPartitions::class => PgAuditPartitions::class,
            AuditSeals::class => PgAuditSeals::class,
            AuditArchives::class => PgAuditArchives::class,
            AuditArchiveCopy::class => PgAuditArchiveCopy::class,
            AuditEncryptionIntents::class => PgAuditEncryptionIntents::class,
            AuditOutboxCarrier::class => PgAuditOutboxCarrier::class,
            AuditTransportState::class => PgAuditTransportState::class,
            AuditSigner::class => SodiumAuditSigner::class,
        ] as $port => $adapter) {
            $this->app->bindIf($port, $adapter);
        }
        $this->app->when([SodiumAuditSigner::class, AuditNetworkFingerprint::class])->needs(FileSecrets::class)
            ->give(fn () => $this->app->make(FileSecrets::class.'@audit'));
        $this->app->when(PgAuditArchiveCopy::class)->needs(Connection::class)->give(fn () => $this->app->make('db')->connection());
        $this->app->bindIf(CellProcessScope::class, static fn (): CellProcessScope => new CellProcessScope(
            gucPrefix: 'flexcrm',
            searchPath: ['feed', 'comms', 'social', 'audit', 'integration', 'ext', 'pg_temp'],
            scopeGucNoun: 'company',
            envPrefix: 'AUDIT_',
            deniedErrorCode: 'audit_scope_denied',
            assertBound: AuditScope::requireBound(...),
        ));
        $this->app->bind(AuditIngestor::class, static fn (Application $app) =>
            new AuditIngestor($app->make(AppendAuditRecordAction::class), $app->make(CellProcessScope::class)->resolve(...),
                $app->make(AuditEncryptionPolicy::class), $app->make(AppendEncryptedAuditRecordAction::class)));
    }

    public function boot(Router $router): void
    {
        if ($this->app instanceof LaravelApplication && $this->app->routesAreCached()) {
            return;
        }
        $routes = 'FlexCrm\\Modules\\Audit\\Presentation\\Http\\AuditRoutes';
        $routes::register($router);
    }
}
