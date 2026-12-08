<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Runtime\QueueRegistry;
use Illuminate\Bus\UniqueLock;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Queue\Connectors\SyncConnector;
use Illuminate\Queue\QueueManager;
use Illuminate\Queue\SyncQueue;
use LogicException;
use Vaulter\Drive\Jobs\PurgeDriveJob;

final class PurgeDriveQueue extends SyncQueue
{
    public function __construct(private readonly Application $app) {}

    public static function register(Application $app): void
    {
        $registry = $app->make(QueueRegistry::class);
        $registry->register(PurgeDriveWorker::TYPE, static fn (array $payload) => $app->make(PurgeDriveWorker::class)->handle($payload));

        // Route Vaulter's after-commit dispatch into the chassis's signed job format.
        $app->make('config')->set('queue.connections.files-drive-purge', ['driver' => 'files-drive-purge']);
        /** @var QueueManager $queues */
        $queues = $app->make('queue');
        $queues->addConnector('files-drive-purge', static fn () => new class($app) extends SyncConnector {
            public function __construct(private readonly Application $app) {}

            public function connect(array $config): PurgeDriveQueue
            {
                return new PurgeDriveQueue($this->app);
            }
        });
        $queues->route(PurgeDriveJob::class, connection: 'files-drive-purge');
    }

    public function push($job, $data = '', $queue = null)
    {
        if (!$job instanceof PurgeDriveJob) {
            throw new LogicException('Drive purge must be dispatched by a verified Files operation.');
        }

        try {
            $scope = $this->app->make('request')->attributes->get(ScopeContext::class);
            if (!$scope instanceof ScopeContext) {
                throw new LogicException('Drive purge must be dispatched by a verified Files operation.');
            }

            return $this->app->make(QueueRegistry::class)->dispatch(
                PurgeDriveWorker::TYPE,
                PurgeDriveWorker::payload($scope, $job->driveId, $job->tenantId),
            );
        } finally {
            // The signed job bypasses Laravel's serialized-job handler, which normally releases this lock.
            if (($job->uniqueLockOwner ?? '') !== '') {
                (new UniqueLock($this->app->make(CacheRepository::class)))->release($job);
            }
        }
    }
}
