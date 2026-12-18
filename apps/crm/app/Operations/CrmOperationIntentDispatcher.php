<?php

declare(strict_types=1);

namespace App\Operations;

use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexCrm\Modules\Projects\Infrastructure\Outbox\ProjectOutboxWorker;
use FlexCrm\Modules\Organization\Infrastructure\Outbox\InitialFilesDirectoryPublisher;
use FlexCrm\Modules\Sales\Infrastructure\Consumers\CrmTenantSelection;
use Illuminate\Contracts\Cache\Factory;
use LogicException;
use Psr\Log\LoggerInterface;
use Tenant\Contracts\Runtime\TenantRuntime;
use Tenant\Data\Context\Purpose;
use Throwable;

final readonly class CrmOperationIntentDispatcher
{
    /** @var array<string, CrmOperationIntentHandler> */
    private array $handlers;

    /** @param iterable<CrmOperationIntentHandler> $handlers */
    public function __construct(
        iterable $handlers,
        private CrmOperationIntentRepository $intents,
        private ScopedDatabasePort $database,
        private TenantRuntime $runtime,
        private CrmTenantSelection $selections,
        private Factory $cache,
        private LoggerInterface $logger,
        private array $trustedKeys,
        private ?ProjectOutboxWorker $projects = null,
        private InitialFilesDirectoryPublisher $initialFilesDirectory = new InitialFilesDirectoryPublisher(),
    ) {
        $byKind = [];
        foreach ($handlers as $handler) {
            if (!$handler instanceof CrmOperationIntentHandler || isset($byKind[$handler->kind()])
                || $handler->kind() === '' || count($byKind) >= 15
                || $handler->maxReconciliationAttempts() < 1 || $handler->maxReconciliationAttempts() > 2147483647) {
                throw new LogicException('Invalid or duplicate CRM operation handler.');
            }
            $byKind[$handler->kind()] = $handler;
        }
        $this->handlers = $byKind;
    }

    /** Each lane owns at most one lease. No subsequent lease is held during I/O. */
    public function dispatch(string $account, string $company): int
    {
        $worker = $this->verifiedRegistry()[$account.'/'.$company]
            ?? throw new LogicException('CRM worker is absent from the signed registry.');
        $selection = $this->selections->resolve($account, [
            'companyId' => $company, 'companyMode' => ScopeMode::Scoped->value,
            'actorId' => $worker['actorId'], 'activeRoleId' => $worker['activeRoleId'],
            'activeRoleSlug' => $worker['activeRoleSlug'], 'orgEpoch' => $worker['orgEpoch'],
        ], $worker['incarnation']);
        $completed = $this->runtime->run($selection, new Purpose('tenant:queue'), function () use ($worker): int {
            $count = 0;
            $firstFailure = null;
            foreach ($this->handlers as $handler) {
                foreach (['uncertain', 'pending'] as $mode) {
                    $lease = $this->database->run(function () use ($handler, $worker, $mode): ?array {
                        $this->assertScope($worker);
                        if ($mode === 'uncertain') {
                            $_ = $this->intents->recover($handler);
                        }
                        $start = hrtime(true);
                        $lease = $this->intents->claim($handler, $mode, 30);

                        return $lease === null ? null : $lease + ['deadline' => $start + (int) $lease['remaining_ns']];
                    });
                    if ($lease === null) {
                        continue;
                    }
                    try {
                        if ($this->deliver($worker, $handler, $lease)) {
                            $count++;
                        } else {
                            $firstFailure ??= new LogicException('CRM operation lease was lost.');
                        }
                    } catch (Throwable $failure) {
                        // Only a local delivery failure permits another claim. Recheck scope after rollback.
                        $this->assertOutsideTransaction();
                        $this->database->run(fn () => $this->assertScope($worker));
                        $firstFailure ??= $failure;
                    }
                }
            }
            try {
                $count += $this->database->run(function () use ($worker): int {
                    $this->assertScope($worker);
                    return $this->initialFilesDirectory->publish($this->database->connection(), $this->database->scope());
                });
            } catch (Throwable $failure) {
                $this->assertOutsideTransaction();
                $firstFailure ??= $failure;
            }
            if ($this->projects) {
                try {
                    $db = $this->database->run(function () use ($worker) {
                        $this->assertScope($worker);
                        $db = $this->database->connection();
                        if ($db->scalar('SELECT current_user', [], false) !== 'crm_core_worker') {
                            throw new LogicException('Project delivery requires the registered worker.');
                        }

                        return $db;
                    });
                    $this->assertOutsideTransaction();
                    $batch = $this->projects->processBatch($db, 'projects-'.$worker['actorId'], 1);
                    $count += $batch['published'];
                } catch (Throwable $failure) {
                    $this->assertOutsideTransaction();
                    $firstFailure ??= $failure;
                }
            }
            if ($firstFailure !== null) {
                throw $firstFailure;
            }

            return $count;
        });
        $this->cache->store('central')->put(self::heartbeatKey($worker), time(), 180);

        return $completed;
    }

    /** Independent of tenant routing and of any live worker process. */
    public function monitor(): int
    {
        $workers = $this->verifiedRegistry();
        if ($workers === []) {
            $this->logger->alert('CRM operation registry has no assigned workers.');

            return 1;
        }
        $missing = 0;
        $store = $this->cache->store('central');
        foreach ($workers as $pair => $worker) {
            $seen = $store->get(self::heartbeatKey($worker));
            if (!is_int($seen) || $seen <= time() - 180 || $seen > time()) {
                $this->logger->alert('CRM operation queue has no active worker.', ['pair' => hash('sha256', $pair)]);
                $missing++;
            }
        }

        return $missing;
    }

    private static function heartbeatKey(array $worker): string
    {
        return 'crm:operations:active:'.hash('sha256', (new JcsCanonicalizer())->canonicalizeValue($worker, zeroFloat: true));
    }

    private function deliver(array $worker, CrmOperationIntentHandler $handler, array $lease): bool
    {
        $command = array_intersect_key($lease, array_flip(['operation_id', 'subject_id', 'actor_id', 'input_digest', 'payload']));
        $deadline = $lease['deadline'];
        $this->assertOutsideTransaction();
        if (hrtime(true) >= $deadline) {
            return false;
        }
        $outcome = null;
        if ($lease['state'] === 'uncertain') {
            try {
                $outcome = $handler->reconcile($command, $deadline);
            } catch (Throwable) {
                $outcome = ['state' => 'uncertain', 'error_code' => 'operation.unconfirmed'];
            }
            if ($outcome === null && $lease['reconcile_only']) {
                // A restored snapshot can predate an effect no longer retained by the provider.
                $outcome = ['state' => 'uncertain', 'error_code' => 'operation.manual_review'];
            }
        }
        if ($outcome === null) {
            $this->database->run(function () use ($worker, $handler, $command): void {
                $this->assertScope($worker);
                $handler->authorize($this->intents->scope(), $command['actor_id'], $command['subject_id'], 'submit');
            });
            $this->assertOutsideTransaction();
            if (hrtime(true) >= $deadline) {
                return false;
            }
            try {
                $outcome = $handler->submit($command, $deadline);
            } catch (Throwable) {
                $outcome = ['state' => 'uncertain', 'error_code' => 'operation.unconfirmed'];
            }
        }
        if ($outcome['state'] === 'uncertain') {
            $after = max($outcome['retry_after_seconds'] ?? 0, $outcome['retry_delay_seconds'] ?? 0);
            if (!is_int($after) || $after > 86400) {
                $outcome = ['state' => 'uncertain', 'error_code' => 'operation.manual_review', 'retry_delay_seconds' => 1];
            } else {
                $delay = min(3000, 30 * (1 << min(7, (int) $lease['reconciliation_attempts'])));
                $outcome['retry_delay_seconds'] = max($after, $delay + random_int(0, intdiv($delay, 5)));
            }
        }
        $this->assertOutsideTransaction();

        return $this->database->run(function () use ($worker, $handler, $lease, $command, $outcome): bool {
            $this->assertScope($worker);
            if (!$this->intents->settle($handler, $lease, $outcome)) {
                return false;
            }
            if ($outcome['state'] !== 'uncertain') {
                $handler->project($command, $outcome);
            }

            return true;
        });
    }

    private function assertOutsideTransaction(): void
    {
        if ($this->database->isActive()) {
            throw new LogicException('CRM delivery requires a committed lease.');
        }
    }

    private function assertScope(array $worker): void
    {
        $scope = $this->intents->scope();
        if ($scope->accountId !== $worker['accountId'] || $scope->scopeId !== $worker['companyId']
            || $scope->incarnation !== $worker['incarnation'] || $scope->binding->recoveryGeneration !== $worker['generation']
            || $scope->actorId !== $worker['actorId'] || $scope->activeRoleId !== $worker['activeRoleId']
            || $scope->activeRoleSlug !== $worker['activeRoleSlug']) {
            throw new LogicException('CRM operation worker binding mismatch.');
        }
    }

    /** @return array<string,array<string,string>> */
    private function verifiedRegistry(): array
    {
        $jcs = new JcsCanonicalizer();
        $raw = getenv('FLEXCRM_OPERATION_REGISTRY');
        if (!is_string($raw) || $raw === '') {
            throw new LogicException('A signed CRM operation registry is required.');
        }
        $registry = json_decode($jcs->canonicalize($raw, zeroFloat: true), true, 8, JSON_THROW_ON_ERROR);
        $signature = $registry['signature'] ?? null;
        unset($registry['signature']);
        $key = $this->trustedKeys[$registry['keyId'] ?? ''] ?? null;
        $decode = static fn (string $text): string => sodium_base642bin($text, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
        if (!is_string($signature) || !is_string($key) || !is_int($registry['expiresAt'] ?? null)
            || $registry['expiresAt'] <= time() || !is_array($registry['workers'] ?? null) || !array_is_list($registry['workers'])
            || !sodium_crypto_sign_verify_detached($decode($signature),
                "crm-operation-workers/v1\0".$jcs->canonicalizeValue($registry, zeroFloat: true), $decode($key))) {
            throw new LogicException('Untrusted CRM operation registry.');
        }
        $pairs = [];
        foreach ($registry['workers'] as $worker) {
            foreach (['accountId', 'companyId', 'actorId', 'activeRoleId', 'incarnation'] as $field) {
                if (!is_string($worker[$field] ?? null) || !UuidV7::isValid($worker[$field])) {
                    throw new LogicException('Invalid CRM operation worker assignment.');
                }
            }
            $pair = $worker['accountId'].'/'.$worker['companyId'];
            if (isset($pairs[$pair]) || !is_string($worker['generation'] ?? null)
                || !is_string($worker['activeRoleSlug'] ?? null) || !is_string($worker['orgEpoch'] ?? null)) {
                throw new LogicException('Invalid or duplicate CRM operation worker assignment.');
            }
            $pairs[$pair] = $worker;
        }

        return $pairs;
    }
}
