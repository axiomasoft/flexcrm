<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction\Application;

use Closure;
use FlexChassis\Wire\Signing\WireContext;
use FlexCrm\Verticals\Construction\Domain\Smeta\Smeta421PrCalculator;
use FlexCrm\Verticals\Construction\Infrastructure\Eloquent\ConstructionRepository;
use FlexCrm\Verticals\Construction\Infrastructure\Smeta\AiGatewaySmetaWireClient;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final readonly class ValidateEstimate421PrHandler
{
    private const PERMISSION = 'cns.estimate.validate';

    public function __construct(
        private ConstructionRepository $repository,
        private AiGatewaySmetaWireClient $ai,
        private Smeta421PrCalculator $calculator,
    ) {}

    public function enqueue(string $id, string $sourceRef, string $sha256): string
    {
        if (!preg_match('~\Avaulter:[a-zA-Z0-9_:.\/-]{1,504}\z~', $sourceRef)
            || !preg_match('/\A[0-9a-f]{64}\z/', $sha256)) {
            throw new InvalidArgumentException('Expected an immutable estimate source.');
        }
        try {
            return $this->repository->write(self::PERMISSION, [], static function (ConnectionInterface $db) use ($id, $sourceRef, $sha256): string {
                $estimate = self::estimate($db, $id);
                $row = (clone $estimate)->lock('FOR UPDATE NOWAIT')->first() ?? throw new NotFoundHttpException();
                $actor = $db->scalar("SELECT current_setting('flexcrm.actor_id')");
                if ($row->status === 'validating' && $row->validation_operation_id !== null
                    && $row->validation_actor_id === $actor && $row->validation_source_ref === $sourceRef
                    && $row->validation_source_sha256 === $sha256) {
                    return $row->validation_operation_id;
                }
                if (!in_array($row->status, ['draft', 'imported', 'validation_failed', 'validated'], true)) {
                    throw new ConflictHttpException();
                }
                $operation = (string) Str::uuid7();
                $estimate->update([
                    'status' => 'validating', 'validation_operation_id' => $operation, 'validation_actor_id' => $actor,
                    'validation_source_ref' => $sourceRef, 'validation_source_sha256' => $sha256,
                    'validation_agenthub_job_id' => null, 'validation_dispatch_after' => null, 'validation_report_json' => null,
                ]);
                return $operation;
            });
        } catch (QueryException $error) {
            if (($error->errorInfo[0] ?? null) !== '55P03') {
                throw $error;
            }
            throw new ConflictHttpException('An estimate validation is being queued.', $error);
        }
    }

    /** Poll the embedded estimate outbox using a fresh, admitted actor context. */
    public function dispatchNext(WireContext $context): ?string
    {
        $row = $this->repository->write(self::PERMISSION, [], static function (ConnectionInterface $db) use ($context): ?object {
            self::assertWorkerScope($db, $context);
            $pending = ConstructionRepository::table($db, 'estimates', $context->companyId)
                ->where('validation_actor_id', $context->actorId)->where('status', 'validating')
                ->whereNotNull('validation_operation_id')->whereNull('validation_agenthub_job_id')
                ->whereRaw('(validation_dispatch_after IS NULL OR validation_dispatch_after <= pg_catalog.clock_timestamp())')
                ->orderBy('validation_operation_id')->lock('FOR UPDATE SKIP LOCKED')
                ->first(['id', 'validation_operation_id']);
            if ($pending !== null) {
                self::estimate($db, $pending->id)->update([
                    'validation_dispatch_after' => $db->raw("pg_catalog.clock_timestamp() + interval '30 seconds'"),
                ]);
            }
            return $pending;
        });
        return $row === null ? null : $this->dispatch($context, $row->id, $row->validation_operation_id);
    }

    /** Dispatch a persisted estimate intent under the worker's re-admitted scope. */
    public function dispatch(WireContext $context, string $id, string $operationId): string
    {
        $row = $this->repository->write(self::PERMISSION, [], static function (ConnectionInterface $db) use ($context, $id, $operationId): object {
            self::assertWorkerScope($db, $context);
            $query = self::estimate($db, $id)->where('validation_actor_id', $context->actorId)
                ->where('status', 'validating')->where('validation_operation_id', $operationId);
            return $query->first() ?? throw new ConflictHttpException();
        });
        if ($row->validation_agenthub_job_id !== null) {
            return $row->validation_agenthub_job_id;
        }

        $receipt = $this->ai->analyze($context, $operationId, [
            'estimate_id' => $id, 'estimate_version' => $row->version_no, 'method' => $row->method,
            'source_ref' => $row->validation_source_ref, 'source_sha256' => $row->validation_source_sha256,
        ]);
        $job = $receipt['agenthub_job_id'] ?? null;
        if (!is_string($job) || !Str::isUuid($job)) {
            throw new ConflictHttpException('AgentHub did not confirm a job.');
        }
        $this->repository->write(self::PERMISSION, [], static function (ConnectionInterface $db) use ($context, $id, $operationId, $job): void {
            self::assertWorkerScope($db, $context);
            $query = self::estimate($db, $id)->where('validation_actor_id', $context->actorId)
                ->where('status', 'validating')->where('validation_operation_id', $operationId);
            if ((clone $query)->whereNull('validation_agenthub_job_id')->update(['validation_agenthub_job_id' => $job]) !== 1
                && !$query->where('validation_agenthub_job_id', $job)->exists()) {
                throw new ConflictHttpException();
            }
        });
        return $job;
    }

    /**
     * Apply a verified, schema-checked ingest receipt to the same operation.
     * The archive callback writes formula_audit.json using the operation ID
     * for idempotency and returns its immutable Vaulter reference.
     */
    public function complete(string $id, string $operationId, string $jobId, array $result, Closure $archive): void
    {
        $pending = $this->repository->write(self::PERMISSION, [], static fn (ConnectionInterface $db): object =>
            self::estimate($db, $id)->where('validation_operation_id', $operationId)
                ->where('validation_agenthub_job_id', $jobId)->first() ?? throw new ConflictHttpException());
        if (in_array($pending->status, ['validated', 'validation_failed'], true) && $pending->validation_report_json !== null) {
            return;
        }
        if ($pending->status !== 'validating' || ($result['source_sha256'] ?? null) !== $pending->validation_source_sha256) {
            throw new ConflictHttpException('Validation result does not match the pending immutable source.');
        }
        [$issues, $calculated] = $this->calculator->audit($pending->method, $result);
        $audit = ['estimate_id' => $id, 'operation_id' => $operationId, 'source_sha256' => $pending->validation_source_sha256,
            'engine' => '421pr_2026', 'findings' => $issues, 'calculation' => $calculated];
        $ref = $archive($operationId, $pending->object_id, 'formula_audit.json', json_encode($audit, JSON_THROW_ON_ERROR));
        if (!is_string($ref) || !str_starts_with($ref, 'vaulter:')) {
            throw new ConflictHttpException('An immutable formula audit is required.');
        }
        $this->repository->write(self::PERMISSION, [], static function (ConnectionInterface $db) use ($id, $operationId, $jobId, $audit, $ref, $issues): void {
            $updated = self::estimate($db, $id)->where('status', 'validating')->where('validation_operation_id', $operationId)
                ->where('validation_agenthub_job_id', $jobId)->update([
                    'status' => $issues === [] ? 'validated' : 'validation_failed',
                    'validation_report_json' => json_encode($audit + ['formula_audit_ref' => $ref], JSON_THROW_ON_ERROR),
                ]);
            if ($updated !== 1 && !self::estimate($db, $id)->where('validation_operation_id', $operationId)
                ->where('validation_agenthub_job_id', $jobId)->whereNotNull('validation_report_json')->exists()) {
                throw new ConflictHttpException();
            }
        });
    }

    private static function assertWorkerScope(ConnectionInterface $db, WireContext $context): void
    {
        if ($context->issuerCell !== 'crm' || $context->audienceCell !== 'ai'
            || $context->companyMode->isSystem()
            || $db->scalar("SELECT current_setting('flexcrm.company_id')") !== $context->companyId
            || $db->scalar("SELECT current_setting('flexcrm.account_id')") !== $context->accountId
            || $db->scalar("SELECT current_setting('flexcrm.actor_id')") !== $context->actorId) {
            throw new ConflictHttpException('Worker context does not match the admitted estimate scope.');
        }
    }

    private static function estimate(ConnectionInterface $db, string $id): \Illuminate\Database\Query\Builder
    {
        return ConstructionRepository::table($db, 'estimates', $db->scalar("SELECT current_setting('flexcrm.company_id')"))->where('id', $id);
    }
}
