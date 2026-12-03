<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Infrastructure\Repositories;

use Closure;
use FlexChassis\Outbox\Contracts\RemoteCustodyTransportInterface;
use FlexChassis\Outbox\Intent\CustodyDigestMismatchException;
use FlexChassis\Outbox\Intent\IntentWorker;
use FlexChassis\Outbox\Intent\RemoteCustodyEffectStore;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexChassis\Wire\Jcs\JcsDigest;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\Organization\Application\Ports\CustodyEffectStorePort;
use FlexCrm\Modules\Organization\Application\Ports\CustodyIntentPort;
use FlexCrm\Modules\Organization\Contracts\Exceptions\OrgConcurrencyException;
use FlexCrm\Modules\Organization\Contracts\Exceptions\OrgStructureException;
use FlexCrm\Modules\Organization\Contracts\HttpProblemException;
use FlexCrm\Modules\Organization\Infrastructure\Persistence\PgConnectionResolver;
use FlexCrm\Modules\Organization\Infrastructure\Wire\ControlPlaneIdentityWireClient;
use FlexCrm\Modules\Organization\Presentation\Http\Requests\OrgProblem;
use Illuminate\Contracts\Foundation\Application;
use PDOException;
use Throwable;

final readonly class PgCustodyRepository implements CustodyEffectStorePort, CustodyIntentPort
{
    public function __construct(
        private PgConnectionResolver $connections,
        private ControlPlaneIdentityWireClient $wire,
        private RemoteCustodyTransportInterface $transport,
        private Application $app,
        private RemoteCustodyEffectStore $effects = new RemoteCustodyEffectStore(rejectFloats: true),
    ) {}

    public function refuseInsideTransaction(): void
    {
        $this->wire->refuseInsideTransaction();
    }

    public function canonicalDigest(array $payload): string
    {
        return JcsDigest::ofCanonical((new JcsCanonicalizer())->canonicalize(
            json_encode($payload, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION), zeroFloat: true,
        ))->value;
    }

    public function validateClaims(array $claims): array
    {
        $validated = $this->wire->context($claims)->claims();

        return $validated + ['claims' => $validated];
    }

    public function prepareOperation(string $accountId, string $scopeId, string $kind, string $key, array $input): array
    {
        try {
            $record = $this->effects->prepareOperation($this->connections->connection(), $accountId, $scopeId, $kind, $key, $input)['record'];
        } catch (CustodyDigestMismatchException) {
            throw new HttpProblemException('idempotency_payload_mismatch', 409);
        }

        return [
            'id' => $record->id, 'scope_id' => $scopeId, 'operation_id' => $record->operationId,
            'status' => $record->status, 'remote_status' => $record->remoteStatus,
        ];
    }

    public function finalizeCas(
        string $id, string $scopeId, string $fromStatus, string $operationId, string $toStatus,
        bool $replayed = false, ?int $remoteStatus = null, ?array $data = null, ?string $error = null,
    ): bool {
        return $this->effects->finalizeCas(
            $this->connections->connection(), $id, $scopeId, $fromStatus, $operationId, $toStatus,
            $replayed, $remoteStatus, $data, $error,
        )->isSucceeded();
    }

    public function sendQuotaCommand(
        string $kind, array $claims, string $operationId, array $input, ?Closure $remainingMs = null,
    ): array {
        return $this->wire->quotaCommand($kind, $claims, $operationId, $input, $remainingMs);
    }

    public function enqueue(string $accountId, string $scopeId, string $intentKind, string $idempotencyKey, array $payload): array
    {
        $intent = (new IntentWorker($this->transport, rejectFloats: true))->enqueue(
            $this->connections->connection(), $accountId, $scopeId, $intentKind, $idempotencyKey, $payload,
        );

        return [
            'account_id' => $intent->accountId, 'scope_id' => $scopeId, 'intent_kind' => $intent->intentKind,
            'idempotency_key' => $intent->idempotencyKey, 'operation_id' => $intent->operationId,
            'input_digest' => $intent->inputDigest, 'canonical_payload_json' => $intent->canonicalPayloadJson,
        ];
    }

    public function schedulePostResponse(callable $callback): void
    {
        $this->app->terminating($callback);
    }

    public function classifyPermanentFailure(Throwable $error): ?string
    {
        if ($error instanceof PDOException) {
            $state = (string) ($error->errorInfo[0] ?? $error->getCode());
            if (str_starts_with($state, '22') || str_starts_with($state, '23')
                || in_array($state, ['42501', '42P01', '42703', 'P0001'], true)) {
                return 'local_sql_'.strtolower($state);
            }

            return null;
        }
        if ($error instanceof HttpProblemException || $error instanceof WireError || $error instanceof OrgProblem) {
            return !$error->retryable && $error->status < 500 ? $error->errorCode : null;
        }

        return $error instanceof OrgStructureException && !$error instanceof OrgConcurrencyException ? $error->errorCode : null;
    }
}
