<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Infrastructure\SocKit;

use Closure;
use FlexChassis\Runtime\SafeTenantRuntime;
use FlexCrm\Modules\Feed\Application\Ports\FeedEntitlements;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use LogicException;
use PDO;
use SocKit\Operations\Contracts\OwnerTransactionRunner;
use SocKit\Operations\Data\OperationHandle;
use SocKit\Support\Data\CommandNamespace;
use Traversable;

final readonly class FeedOwnerTransactionRunner implements OwnerTransactionRunner
{
    public function __construct(
        private DatabaseManager $database,
        private SafeTenantRuntime $runtime,
        private SocKitActor $actors,
        private FeedEntitlements $entitlements,
    ) {}

    public function read(Connection $connection, OperationHandle $handle, ?CommandNamespace $namespace, Closure $read): mixed
    {
        return $this->run($connection, $handle, $namespace, $read);
    }

    public function transaction(Connection $connection, OperationHandle $handle, ?CommandNamespace $namespace, Closure $write): mixed
    {
        return $this->run($connection, $handle, $namespace, $write);
    }

    private function run(Connection $connection, OperationHandle $handle, ?CommandNamespace $namespace, Closure $work): mixed
    {
        $pdo = $connection->getRawPdo();
        if (!$pdo instanceof PDO || $connection !== $this->database->connection('pgsql')
            || $connection->transactionLevel() !== 0 || $pdo->inTransaction()) {
            throw new LogicException('SocKit requires an idle, verified Feed owner connection.');
        }

        if ($this->actors->provisioning()) {
            if ($namespace !== null && $namespace->action !== 'sockit.surfaces.create') {
                throw new LogicException('Feed surface provisioner cannot execute non-lifecycle commands.');
            }
            if (!$this->actors->canProvisionSurface($handle->actor, $handle->surface)) {
                throw new LogicException('SocKit surface provisioner authority mismatch.');
            }
            [$access, $meta] = $this->actors->provisioner(refresh: true);
            $this->entitlements->requireFeature($access, 'soc.feed.enabled');
            $gucs = is_array($meta['extension_gucs'] ?? null) ? $meta['extension_gucs'] : [];
            $scope = $access->scope->withExtensionGucs($gucs);

            return $this->executeInRuntime($connection, $pdo, $scope, $work);
        }

        if ($this->actors->publishing()) {
            if ($namespace !== null && $namespace->action !== 'posts.create') {
                throw new LogicException('Feed publisher cannot execute non-publication commands.');
            }
            if (!$this->actors->canPublishSurface($handle->actor, $handle->surface)) {
                throw new LogicException('SocKit publisher authority mismatch.');
            }
            [$access, $meta] = $this->actors->publisher(refresh: true);
            $this->entitlements->requireFeature($access, 'soc.feed.enabled');
            $gucs = is_array($meta['extension_gucs'] ?? null) ? $meta['extension_gucs'] : [];
            $scope = $access->scope->withExtensionGucs($gucs);

            return $this->executeInRuntime($connection, $pdo, $scope, $work);
        }

        // Surface lookup is unnamespaced. No lifecycle, receipt or publication command is admitted.
        if ($namespace !== null || !$this->actors->canReadSurface($handle->actor, $handle->surface)) {
            throw new LogicException('SocKit requires an idle, verified Feed owner connection.');
        }
        [$access, $versions] = $this->actors->reader(refresh: true);
        $this->entitlements->requireFeature($access, 'soc.feed.enabled');

        return $this->runtime->run($connection, $access->scope, function (Connection $db) use ($connection, $pdo, $work, $access, $versions, $handle) {
            if ($db !== $connection || $db->getRawPdo() !== $pdo || $db->transactionLevel() !== 1 || !$pdo->inTransaction()
                || $db->scalar('SHOW transaction_isolation', useReadPdo: false) !== 'read committed') {
                throw new LogicException('SocKit requires READ COMMITTED on the verified owner PDO.');
            }
            $scope = $access->scope;
            if ($versions['expires_at'] <= time() || $db->scalar(
                'SELECT access.verify_feed_surface_read_v1(?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [$scope->accountId, $scope->scopeId, $scope->actorId, $scope->activeRoleId, $handle->actor->onBehalfOf?->id,
                    $versions['session_id'], $versions['assignment_id'], $versions['role_revision'], $versions['session_epoch'],
                    $versions['access_epoch'], $versions['org_scope_epoch'], $versions['hierarchy_epoch'], $versions['policy_epoch']],
                false,
            ) !== true) {
                throw new LogicException('Feed surface authority is stale.');
            }
            $result = $work();
            if ($result instanceof Closure || $result instanceof Traversable || $result instanceof \PDOStatement) {
                throw new LogicException('Owner SQL results must be materialized.');
            }

            return $result;
        });
    }

    private function executeInRuntime(Connection $connection, PDO $pdo, \FlexChassis\Kernel\Scope\ScopeContext $scope, Closure $work): mixed
    {
        return $this->runtime->run($connection, $scope, function (Connection $db) use ($connection, $pdo, $work) {
            if ($db !== $connection || $db->getRawPdo() !== $pdo || $db->transactionLevel() !== 1 || !$pdo->inTransaction()
                || $db->scalar('SHOW transaction_isolation', useReadPdo: false) !== 'read committed') {
                throw new LogicException('SocKit requires READ COMMITTED on the verified owner PDO.');
            }
            $result = $work();
            if ($result instanceof Closure || $result instanceof Traversable || $result instanceof \PDOStatement) {
                throw new LogicException('Owner SQL results must be materialized.');
            }

            return $result;
        });
    }
}
