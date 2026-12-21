<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Infrastructure\Wire;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Wire\Client\WireClient;
use FlexChassis\Wire\Client\WireDeadlineBudget;
use FlexChassis\Wire\Signing\WireContext;
use FlexChassis\Wire\WireOperation;
use FlexChassis\Wire\WireOutcome;
use FlexChassis\Wire\WireProtocol;
use Illuminate\Database\DatabaseManager;
use RuntimeException;

/**
 * CRM Workflows Wire client for Files signing evidence recording and status reconciliation.
 * Always executes at DB transaction level 0 (S04) and preserves operationId across retries.
 */
final readonly class FilesSigningEvidenceClient
{
    public const string RECORD_PATH = '/internal/v1/files/signing-evidence/verify-and-record';
    public const string RECORD_OPERATION = 'files.signing.evidence.record';
    public const string STATUS_PATH = '/internal/v1/files/signing-evidence/status';
    public const string STATUS_OPERATION = 'files.signing.evidence.status';

    public function __construct(
        private WireClient $client,
        private WireProtocol $protocol,
        private DatabaseManager $database,
    ) {}

    /**
     * @param array<string, mixed> $payload
     * @return array{status: int, outcome: string, replayed: bool, data: ?object, retryAfter: ?int}
     */
    #[\NoDiscard]
    public function verifyAndRecord(ScopeContext $scope, string $operationId, array $payload, int $budgetMs = 5000): array
    {
        $this->assertOutsideTransaction();

        $receipt = $this->client->call(
            new WireOperation(self::RECORD_OPERATION, 'POST', self::RECORD_PATH, mutation: true),
            $this->context($scope),
            $operationId,
            $operationId,
            json_encode($payload, JSON_THROW_ON_ERROR),
            budget: WireDeadlineBudget::start($budgetMs),
        );

        return [
            'status' => $receipt->result->status,
            'outcome' => $receipt->result->outcome->value,
            'replayed' => $receipt->replayed,
            'data' => $receipt->result->data,
            'retryAfter' => $receipt->result->outcome === WireOutcome::Unknown ? 2 : null,
        ];
    }

    /**
     * @return array{status: int, outcome: string, data: ?object}
     */
    #[\NoDiscard]
    public function status(
        ScopeContext $scope,
        string $operationId,
        string $envelopeRef,
        string $attemptRef,
        string $receiptRef,
        int $budgetMs = 3000,
    ): array {
        $this->assertOutsideTransaction();

        $receipt = $this->client->call(
            new WireOperation(self::STATUS_OPERATION, 'POST', self::STATUS_PATH, mutation: false),
            $this->context($scope),
            $operationId,
            null,
            json_encode([
                'operationId' => $operationId,
                'envelopeRef' => $envelopeRef,
                'attemptRef' => $attemptRef,
                'receiptRef' => $receiptRef,
            ], JSON_THROW_ON_ERROR),
            budget: WireDeadlineBudget::start($budgetMs),
        );

        return [
            'status' => $receipt->result->status,
            'outcome' => $receipt->result->outcome->value,
            'data' => $receipt->result->data,
        ];
    }

    private function assertOutsideTransaction(): void
    {
        foreach ($this->database->getConnections() as $connection) {
            if ($connection->transactionLevel() !== 0) {
                throw new RuntimeException('External Wire I/O is forbidden inside an open DB transaction (S04).');
            }
        }
    }

    private function context(ScopeContext $scope): WireContext
    {
        $versions = [];
        foreach (['role_revision', 'policy_epoch', 'access_epoch', 'org_epoch'] as $name) {
            $value = $scope->extensionGucs['flexcrm.'.$name] ?? '1';
            $parsed = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $versions[$name] = $parsed !== false ? $parsed : 1;
        }

        return WireContext::fromClaims($versions + [
            'issuer_cell' => 'crm',
            'audience_cell' => 'files',
            'account_id' => $scope->accountId,
            'incarnation' => $scope->incarnation,
            'company_id' => $scope->scopeId,
            'company_mode' => $scope->scopeMode->value,
            'actor_id' => $scope->actorId,
            'active_role_id' => $scope->activeRoleId,
            'active_role_slug' => $scope->activeRoleSlug,
            'hop_count' => 0,
            'nonce' => bin2hex(random_bytes(16)),
            'issued_at_unix_ms' => (int) (microtime(true) * 1000),
        ], $this->protocol->headers);
    }
}
