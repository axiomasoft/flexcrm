<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Infrastructure\Repositories;

use App\Operations\OperationReceiptStore;
use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Json\{JcsCanonicalizer, JcsDigest};
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Runtime\Operations\OperationResultEnvelope;
use FlexChassis\Wire\Client\WireDeadlineBudget;
use FlexCrm\Modules\Access\Contracts\PreparedAuthorization;
use FlexCrm\Modules\Tasks\Application\Dtos\RecordTaskResultInput;
use FlexCrm\Modules\Tasks\Domain\Task\TaskRuleViolation;
use FlexCrm\Modules\Tasks\Infrastructure\Wire\{ResolveFilesPointerClient, RetainRevisionClient};
use FlexCrm\Sdk\Operations\OperationContext;

final readonly class AttachResultRevisionRepository
{
    public const string PREPARE = 'tasks.task.result_prepare';
    public const string CONFIRM = 'tasks.task.result_confirmed';

    public function __construct(
        private ScopedDatabasePort $db,
        private OperationReceiptStore $receipts,
        private JcsCanonicalizer $jcs,
        private ResolveFilesPointerClient $files,
        private RetainRevisionClient $retention,
    ) {}

    public static function stepKey(string $operation, string $key): string
    {
        return 'task-result:'.hash('sha256', $operation."\n".$key);
    }

    private function digest(RecordTaskResultInput $input): string
    {
        return JcsDigest::ofCanonical($this->jcs->canonicalizeValue((array) $input))->value;
    }

    private function receipt(string $operation, PreparedAuthorization $grant, OperationContext $ctx, RecordTaskResultInput $input): ?array
    {
        try {
            return $this->receipts->fence($this->db->connection(), $operation, self::stepKey($operation, $ctx->idempotencyKey),
                $this->digest($input), $grant->principalId)?->payload;
        } catch (DomainProblem $error) {
            throw match ($error->errorCode) {
                'protocol.idempotency_payload_mismatch' => TaskRuleViolation::conflict('idempotency_conflict', 'This key belongs to a different request.'),
                'protocol.command_in_progress' => TaskRuleViolation::conflict('command_in_progress', 'Retry the task operation.', true),
                default => $error,
            };
        }
    }

    public function assertNoDifferentPreparation(PreparedAuthorization $grant, OperationContext $ctx, RecordTaskResultInput $input): void
    {
        if ($ctx->idempotencyKey !== null) {
            $this->receipt(self::PREPARE, $grant, $ctx, $input);
        }
    }

    /** Persist the stable root before any Files call. */
    public function prepare(PreparedAuthorization $grant, OperationContext $ctx, RecordTaskResultInput $input): array
    {
        $existing = $this->receipt(self::PREPARE, $grant, $ctx, $input);
        if ($existing === null) {
            $existing = ['operationId' => $ctx->operationId->value];
            $this->receipts->store($this->db->connection(), self::PREPARE, self::stepKey(self::PREPARE, $ctx->idempotencyKey), $this->digest($input),
                $grant->principalId, new OperationResultEnvelope(200, $existing));
        }
        if (!UuidV7::isValid($existing['operationId'] ?? null)) {
            throw TaskRuleViolation::conflict('file_unavailable', 'Invalid attachment preparation.');
        }

        return ['operationId' => $existing['operationId'], 'scope' => $this->db->scope()];
    }

    /** All remote calls occur after commit; the same durable root yields the same retention keys. */
    public function resolveAndRetain(ScopeContext $scope, PreparedAuthorization $grant, OperationContext $ctx,
        RecordTaskResultInput $input, string $root): array
    {
        $budget = WireDeadlineBudget::start(min(3000, $ctx->remainingBudgetMs(hrtime(true))));
        $verified = [];
        foreach ($input->result['files'] as $reference) {
            $verified[] = $this->files->resolve($scope, $grant, $ctx, $reference, $budget);
        }
        foreach ($verified as $ordinal => $reference) {
            $digest = hash('sha256', $root.'/retain/'.($ordinal + 1));
            $prefix = substr(str_replace('-', '', $root), 0, 12);
            $hex = $prefix.'7'.substr($digest, 0, 3).'8'.substr($digest, 3, 15);
            $id = substr($hex, 0, 8).'-'.substr($hex, 8, 4).'-'.substr($hex, 12, 4).'-'.substr($hex, 16, 4).'-'.substr($hex, 20, 12);
            $this->retention->retain($scope, $grant, $ctx, $reference, $id, 'task-result:'.$root.':'.($ordinal + 1), $budget);
        }

        return ['operationId' => $root, 'files' => $verified];
    }

    /** The verified result is recorded in the same transaction as the attempt, links, event and final receipt. */
    public function remember(PreparedAuthorization $grant, OperationContext $ctx, RecordTaskResultInput $input, array $verified): void
    {
        $existing = $this->receipt(self::CONFIRM, $grant, $ctx, $input);
        if ($existing !== null) {
            if ($existing !== $verified) {
                throw TaskRuleViolation::conflict('file_unavailable', 'The retained revision set changed.');
            }
            return;
        }
        $this->receipts->store($this->db->connection(), self::CONFIRM, self::stepKey(self::CONFIRM, $ctx->idempotencyKey), $this->digest($input),
            $grant->principalId, new OperationResultEnvelope(200, $verified));
    }

}
