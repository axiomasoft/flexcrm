<?php

declare(strict_types=1);

namespace FlexChassis\Runtime;

use FlexChassis\Kernel\Database\StateMachineSqlGuard;
use FlexChassis\Outbox\DirtySet\RuntimePoisonedException;
use FlexChassis\Runtime\Fpm\FpmChildHygieneGuard;
use FlexChassis\Runtime\Http\ContextRequestBoundaryMiddleware;
use FlexChassis\Runtime\Http\ProblemExceptionHandler;
use FlexChassis\Runtime\Http\ProblemProjector;
use FlexChassis\Runtime\Http\ProblemProjectorConfig;
use FlexChassis\Runtime\Json\StrictJsonLexicalGuard;
use FlexChassis\Runtime\Observability\OtelPiiRedactor;
use FlexChassis\Runtime\Operations\OperationPipeline;
use FlexChassis\Runtime\Operations\PipelineHooks;
use FlexChassis\Wire\WireProtocol;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Events\ConnectionEstablished;
use Illuminate\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use Psr\Log\LoggerInterface;
use RuntimeException;

final class RuntimeServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $enforcePinnedFlags = static function (): void {
            config()->set('cache.serializable_classes', false);
            $pinnedFalse = config('runtime.pinned_config_false', []);
            if (is_array($pinnedFalse)) {
                foreach ($pinnedFalse as $key) {
                    if (is_string($key) && $key !== '') {
                        config()->set($key, false);
                    }
                }
            }
        };
        $enforcePinnedFlags();
        $this->app->booting($enforcePinnedFlags);

        $this->app->singleton(ConnectionHygiene::class);
        $this->app->singleton(StateMachineSqlGuard::class);
        $this->app->singleton(TenantSqlGuard::class);
        $this->app->singleton(SqlGuardChain::class);
        $this->app->singleton(ProgressHeartbeat::class, static fn (Application $app) =>
            new ProgressHeartbeat($app->storagePath('runtime-progress')));
        $this->app->singleton(FileSecrets::class, static function (): FileSecrets {
            $dir = config('runtime.secrets_dir');
            if (is_string($dir) && $dir !== '') {
                return new FileSecrets($dir);
            }
            $serviceId = config('runtime.service_id');
            if (!is_string($serviceId) || $serviceId === '') {
                throw new RuntimeException('Missing runtime.service_id for FileSecrets mount.');
            }
            return new FileSecrets('/run/secrets/'.$serviceId);
        });
        $this->app->singleton(QueueRegistry::class, static fn (Application $app) =>
            new QueueRegistry($app->make(FileSecrets::class), $app->make(ConnectionHygiene::class)));
        $this->app->singleton(FpmChildHygieneGuard::class, static function (Application $app): FpmChildHygieneGuard {
            $tmpDir = $app->bound(ConfigRepository::class)
                ? $app->make(ConfigRepository::class)->get('runtime.fpm_request_tmp_dir')
                : null;

            return new FpmChildHygieneGuard(is_string($tmpDir) && $tmpDir !== '' ? $tmpDir : null);
        });
        $this->app->singleton(OtelPiiRedactor::class, static function (Application $app): OtelPiiRedactor {
            if (! $app->bound(ConfigRepository::class)) {
                return new OtelPiiRedactor();
            }

            $config = $app->make(ConfigRepository::class);
            $rawExtraKeys = $config->get('runtime.otel_pii.extra_sensitive_key_patterns', []);
            /** @var list<string> $extraKeys */
            $extraKeys = is_array($rawExtraKeys)
                ? array_values(array_filter($rawExtraKeys, static fn (mixed $v): bool => is_string($v) && $v !== ''))
                : [];

            $rawExtraDetectors = $config->get('runtime.otel_pii.extra_value_detectors', []);
            /** @var array<string, string> $extraDetectors */
            $extraDetectors = [];
            if (is_array($rawExtraDetectors)) {
                foreach ($rawExtraDetectors as $kind => $pattern) {
                    if (is_string($kind) && $kind !== '' && is_string($pattern) && $pattern !== '') {
                        $extraDetectors[$kind] = $pattern;
                    }
                }
            }

            $rawPreserve = $config->get('runtime.otel_pii.preserve_keys');
            /** @var list<string> $preserveKeys */
            $preserveKeys = is_array($rawPreserve)
                ? array_values(array_filter($rawPreserve, static fn (mixed $v): bool => is_string($v) && $v !== ''))
                : OtelPiiRedactor::DEFAULT_PRESERVE_KEYS;

            return new OtelPiiRedactor(
                extraSensitiveKeyPatterns: $extraKeys,
                extraValueDetectors: $extraDetectors,
                preserveKeys: $preserveKeys,
                redactTenDigitTaxId: (bool) $config->get('runtime.otel_pii.redact_ten_digit_tax_id', false),
            );
        });
        $this->registerOperationRuntime();
    }

    /**
     * Stateless operation runtime services: every instance is immutable, so singletons/scoped
     * bindings never carry request state between requests of a long-lived worker.
     */
    private function registerOperationRuntime(): void
    {
        $this->app->singleton(StrictJsonLexicalGuard::class, static fn (): StrictJsonLexicalGuard => new StrictJsonLexicalGuard());
        $this->app->singleton(ProblemProjectorConfig::class, static function (Application $app): ProblemProjectorConfig {
            $config = $app->make(ConfigRepository::class);
            $prefix = $config->get('runtime.problem_type_prefix');

            return ProblemProjectorConfig::forEnvironment(
                (string) $app->environment(),
                is_string($prefix) && $prefix !== '' ? $prefix : 'urn:chassis:error:',
                (bool) $config->get('runtime.problem_emit_legacy_v1', true),
                (bool) $config->get('app.debug', false),
            );
        });
        $this->app->singleton(ProblemProjector::class, static fn (Application $app): ProblemProjector =>
            new ProblemProjector($app->make(ProblemProjectorConfig::class)));
        $this->app->singleton(ProblemExceptionHandler::class, static fn (Application $app): ProblemExceptionHandler =>
            new ProblemExceptionHandler(
                $app->make(ProblemProjector::class),
                $app->make(ProblemProjectorConfig::class)->errorUrnPrefix,
                self::logger($app),
                static fn (): ?WireProtocol => $app->bound(WireProtocol::class) ? $app->make(WireProtocol::class) : null,
            ));
        // PipelineHooks are supplied by the host cell bridge; resolution fails closed until bound.
        $this->app->scoped(OperationPipeline::class, static fn (Application $app): OperationPipeline => new OperationPipeline(
            $app->make(PipelineHooks::class),
            static function () use ($app): ConnectionInterface {
                $name = $app->make(ConfigRepository::class)->get('runtime.operation_connection');

                return $app->make(DatabaseManager::class)->connection(is_string($name) && $name !== '' ? $name : null);
            },
            $app->make(StrictJsonLexicalGuard::class),
            logger: self::logger($app),
        ));
    }

    private static function logger(Application $app): ?LoggerInterface
    {
        if (! $app->bound(LoggerInterface::class) && ! $app->bound('log')) {
            return null;
        }
        return $app->make(LoggerInterface::class);
    }

    public function boot(TenantQueueRegistrar $queues, SqlGuardChain $sql, Dispatcher $events, DatabaseManager $db): void
    {
        $queues->register();
        $this->callAfterResolving(ExceptionHandler::class, function (ExceptionHandler $handler): void {
            $prefix = $this->app->bound('config')
                ? $this->app->make(ConfigRepository::class)->get('runtime.problem_type_prefix', 'urn:app:error:')
                : 'urn:app:error:';
            ContextRequestBoundaryMiddleware::registerExceptionRenderer(
                $handler,
                is_string($prefix) && $prefix !== '' ? $prefix : 'urn:app:error:',
            );
        });
        $events->listen(ConnectionEstablished::class, static fn (ConnectionEstablished $e) => $sql->attach($e->connection));
        foreach ($db->getConnections() as $connection) {
            $sql->attach($connection);
        }
        $markScheduler = static function (): void {
            try {
                app(ConnectionHygiene::class)->assertIdle();
                app(ProgressHeartbeat::class)->mark('scheduler');
            } catch (RuntimePoisonedException $failure) {
                self::abortPoisoned($failure);
            }
        };
        $events->listen(ScheduledTaskFinished::class, $markScheduler);
        $events->listen(CommandStarting::class, static function (CommandStarting $event) use ($markScheduler): void {
            if ($event->command === 'schedule:run') {
                $markScheduler();
            }
        });
    }

    public static function abortPoisoned(RuntimePoisonedException $failure): never
    {
        error_log($failure->getMessage());
        exit(ConnectionHygiene::POISON_EXIT);
    }
}
