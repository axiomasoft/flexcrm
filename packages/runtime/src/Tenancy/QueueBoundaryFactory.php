<?php

declare(strict_types=1);

namespace FlexChassis\Runtime\Tenancy;

use Closure;
use FlexChassis\Outbox\DirtySet\RuntimePoisonedException;
use FlexChassis\Runtime\ConnectionHygiene;
use FlexChassis\Runtime\QueueRegistry;
use FlexChassis\Runtime\RuntimeServiceProvider;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Console\Scheduling\ScheduleInterruptCommand;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Providers\ArtisanServiceProvider;
use Illuminate\Queue\Console\RestartCommand;
use Illuminate\Queue\Console\WorkCommand;
use Illuminate\Queue\Worker;
use LogicException;
use Tenant\Contracts\Runtime\TenantRuntime;
use Tenant\Data\Context\Purpose;
use Tenant\Data\Context\Selection;
use Tenant\Exceptions\Context\ContextDenied;
use Tenant\Exceptions\Runtime\RuntimePoisoned;
use Throwable;

final readonly class QueueBoundaryFactory
{
    /** @param Closure(): string $activeGeneration */
    public function __construct(
        private QueueRegistry $registry,
        private TenantRuntime $runtime,
        private Closure $activeGeneration,
    ) {}

    /** Keep worker control keys out of the default tenant cache. */
    public static function registerControlCommands(Application $app): void
    {
        $app->register(ArtisanServiceProvider::class);
        $central = static fn (Application $app): Repository => $app->make(CacheFactory::class)->store('central');
        $app->when(ScheduleInterruptCommand::class)->needs(Repository::class)->give($central);
        $app->afterResolving(Schedule::class, static fn (Schedule $schedule) => $schedule->useCache('central'));
        $app->singleton(RestartCommand::class, static fn (Application $app) => new RestartCommand($central($app)));
        $app->singleton(WorkCommand::class, static function (Application $app) use ($central): WorkCommand {
            $worker = $app->make('queue.worker');
            if (!$worker instanceof Worker) {
                throw new LogicException('Expected a Laravel queue worker.');
            }

            return new WorkCommand($worker, $central($app));
        });
    }

    /**
     * Build a flat, JCS/HMAC-compatible payload carrying the operation key and expected versions
     * without embedding any live session state.
     *
     * @param array<string, int> $versions
     * @param array<string, bool|int|string|null> $data
     * @return array<string, bool|int|string|null>
     */
    public static function envelopePayload(
        string $operationRef,
        string $recoveryGeneration,
        array $versions = [],
        array $data = [],
    ): array {
        if (!self::isValidOperationKey($operationRef)) {
            throw new LogicException('Operation key must be a non-empty printable string up to 128 bytes.');
        }

        $payload = $data;
        $payload['operation_ref'] = $operationRef;
        $payload['recovery_generation'] = $recoveryGeneration;
        foreach (self::VERSION_FIELDS as $field) {
            if (array_key_exists($field, $versions)) {
                $payload[$field] = $versions[$field];
            }
        }

        return $payload;
    }

    /** @var list<string> */
    private const array VERSION_FIELDS = [
        'binding_version',
        'placement_epoch',
        'policy_epoch',
        'staff_epoch',
        'venue_authority_epoch',
    ];

    /**
     * The registry calls this only after the worker boundary resets connections and verifies the envelope.
     *
     * @param Closure(array<string, bool|int|string|null>): Selection $select
     * @param Closure(array<string, bool|int|string|null>): mixed $handle
     */
    public function register(string $type, Closure $select, Closure $handle): void
    {
        $this->registry->register($type, function (array $payload) use ($select, $handle): mixed {
            try {
                $selection = $select($payload);
                if (!TenantSelectionMode::isTenant($selection)) {
                    throw new ContextDenied();
                }

                return $this->runtime->run($selection, new Purpose('tenant:queue'), function () use ($payload, $handle): mixed {
                    RecoveryGenerationFence::assertMatches(($this->activeGeneration)(), $payload['recovery_generation'] ?? null);

                    return $handle($payload);
                });
            } catch (Throwable $failure) {
                $this->abortIfPoisoned();

                throw $failure;
            }
        });
    }

    /**
     * Register a queue handler that re-evaluates tenant scope and independent versions at receive time,
     * preserves operation_ref (or legacy idempotency_key) without carrying a live session, checks prior
     * outcome before invoking the handler, and records contested work for operator reconciliation.
     *
     * @param Closure(array<string, bool|int|string|null>): Selection $select
     * @param Closure(array<string, bool|int|string|null>): mixed $handle
     * @param Closure(string): ?array{status: string, result?: mixed} $lookupOutcome
     * @param Closure(array<string, bool|int|string|null>): void $recordReconciliation
     * @param (Closure(array<string, bool|int|string|null>): array<string, int|string>)|null $currentVersions
     */
    public function registerReevaluated(
        string $type,
        Closure $select,
        Closure $handle,
        Closure $lookupOutcome,
        Closure $recordReconciliation,
        ?Closure $currentVersions = null,
    ): void {
        $this->registry->register($type, function (array $payload) use (
            $type,
            $select,
            $handle,
            $lookupOutcome,
            $recordReconciliation,
            $currentVersions,
        ): mixed {
            $operationKey = self::extractOperationKey($payload);
            if ($operationKey === null) {
                $recordReconciliation([
                    'type' => $type,
                    'operation_ref' => null,
                    'reason' => 'missing_operation_key',
                ]);
                throw new ContextDenied();
            }

            $recorded = false;
            $record = static function (array $entry) use (&$recorded, $recordReconciliation): void {
                if (!$recorded) {
                    $recorded = true;
                    /** @var array<string, bool|int|string|null> $entry */
                    $recordReconciliation($entry);
                }
            };

            try {
                $selection = $select($payload);
                if (!TenantSelectionMode::isTenant($selection)) {
                    $record([
                        'type' => $type,
                        'operation_ref' => $operationKey,
                        'reason' => 'non_tenant_selection',
                    ]);
                    throw new ContextDenied();
                }

                return $this->runtime->run($selection, new Purpose('tenant:queue'), function () use (
                    $type,
                    $payload,
                    $operationKey,
                    $handle,
                    $lookupOutcome,
                    $record,
                    $currentVersions,
                ): mixed {
                    try {
                        RecoveryGenerationFence::assertMatches(($this->activeGeneration)(), $payload['recovery_generation'] ?? null);
                    } catch (RecoveryGenerationFence $fence) {
                        $record([
                            'type' => $type,
                            'operation_ref' => $operationKey,
                            'reason' => 'fenced_recovery_generation',
                        ]);
                        throw $fence;
                    }

                    if ($currentVersions !== null) {
                        $actual = $currentVersions($payload);
                        foreach (self::VERSION_FIELDS as $field) {
                            if (!array_key_exists($field, $payload) || $payload[$field] === null) {
                                continue;
                            }
                            if (!array_key_exists($field, $actual) || $actual[$field] !== $payload[$field]) {
                                $record([
                                    'type' => $type,
                                    'operation_ref' => $operationKey,
                                    'reason' => 'version_mismatch',
                                    'mismatched_field' => $field,
                                    'expected' => $payload[$field],
                                    'actual' => $actual[$field] ?? null,
                                ]);
                                throw new ContextDenied();
                            }
                        }
                    }

                    $existing = $lookupOutcome($operationKey);
                    if ($existing !== null) {
                        if ($existing['status'] === 'committed') {
                            return $existing['result'] ?? null;
                        }
                        $record([
                            'type' => $type,
                            'operation_ref' => $operationKey,
                            'reason' => 'outcome_reconciliation_required',
                            'prior_status' => $existing['status'],
                        ]);
                        throw new LogicException('Outcome reconciliation required for operation: '.$operationKey);
                    }

                    return $handle($payload);
                });
            } catch (ContextDenied $denied) {
                $record([
                    'type' => $type,
                    'operation_ref' => $operationKey,
                    'reason' => 'access_revoked',
                ]);
                $this->abortIfPoisoned();
                throw $denied;
            } catch (Throwable $failure) {
                $this->abortIfPoisoned();
                throw $failure;
            }
        });
    }

    /** @param array<string, bool|int|string|null> $payload */
    private static function extractOperationKey(array $payload): ?string
    {
        $candidate = $payload['operation_ref'] ?? $payload['idempotency_key'] ?? null;

        return is_string($candidate) && self::isValidOperationKey($candidate) ? $candidate : null;
    }

    private static function isValidOperationKey(string $value): bool
    {
        return $value !== '' && strlen($value) <= 128 && preg_match('/[\x00-\x1f\x7f]/', $value) !== 1;
    }

    private function abortIfPoisoned(): void
    {
        try {
            $this->runtime->current();
        } catch (RuntimePoisoned $poison) {
            RuntimeServiceProvider::abortPoisoned(
                new RuntimePoisonedException('Tenant worker failed to restore its frame.', ConnectionHygiene::POISON_EXIT, $poison),
            );
        }
    }
}
