<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Infrastructure;

use Closure;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use PDO;
use Throwable;

/**
 * Append-only WORM audit journal persisted in `ai_agt.action_journal`.
 * Strictly exposes `SELECT` and `INSERT` semantics (zero `UPDATE` / `DELETE` operations)
 * and chains each entry with a tamper-evident SHA-256 RFC 8785 JCS digest.
 */
final readonly class ActionJournal
{
    /**
     * @param ?Closure(array<string, mixed>): void $writer
     * @param ?Closure(string, string, string): list<array<string, mixed>> $reader
     * @param ?Closure(string, string): ?string $lastHashReader
     */
    private function __construct(
        private ?PDO $pdo = null,
        private ?Closure $writer = null,
        private ?Closure $reader = null,
        private ?Closure $lastHashReader = null,
        private JcsCanonicalizer $jcs = new JcsCanonicalizer(),
    ) {}

    #[\NoDiscard]
    public static function forPdo(PDO $pdo, ?JcsCanonicalizer $jcs = null): self
    {
        return new self(
            pdo: $pdo,
            jcs: $jcs ?? new JcsCanonicalizer(),
        );
    }

    /**
     * @param Closure(array<string, mixed>): void $writer
     * @param Closure(string, string, string): list<array<string, mixed>> $reader
     * @param Closure(string, string): ?string $lastHashReader
     */
    #[\NoDiscard]
    public static function forClosures(
        Closure $writer,
        Closure $reader,
        Closure $lastHashReader,
        ?JcsCanonicalizer $jcs = null,
    ): self {
        return new self(
            writer: $writer,
            reader: $reader,
            lastHashReader: $lastHashReader,
            jcs: $jcs ?? new JcsCanonicalizer(),
        );
    }

    /**
     * Appends an immutable confirmation decision record into `ai_agt.action_journal`.
     *
     * @param array<string, mixed> $entry
     * @return array{id: string, entry_hash: string, prev_hash: ?string}
     */
    #[\NoDiscard]
    public function append(array $entry): array
    {
        $accountId = (string) ($entry['account_id'] ?? '');
        $companyId = (string) ($entry['company_id'] ?? '');
        $gateId = (string) ($entry['gate_id'] ?? '');
        $decision = (string) ($entry['decision'] ?? '');

        if ($accountId === '' || $companyId === '' || $gateId === '' || ! in_array($decision, ['approved', 'rejected'], true)) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'ai.action_journal_entry_invalid',
                detail: 'ActionJournal entry requires non-empty account_id, company_id, gate_id, and approved|rejected decision.',
                httpStatusOverride: 422,
            );
        }

        $id = UuidV7::generate();
        /** @var array<string, mixed> $outcome */
        $outcome = is_array($entry['outcome'] ?? null) ? $entry['outcome'] : [];
        $recordedAt = is_int($entry['recorded_at'] ?? null) ? $entry['recorded_at'] : time();

        if ($this->pdo !== null) {
            return $this->runInTenantTx($this->pdo, $accountId, $companyId, function (PDO $pdo) use (
                $id,
                $accountId,
                $companyId,
                $gateId,
                $entry,
                $decision,
                $outcome,
                $recordedAt,
            ): array {
                $prevHash = $this->readLastHashOnPdo($pdo, $accountId, $companyId);
                $built = $this->buildCanonicalEntry($id, $accountId, $companyId, $gateId, $entry, $decision, $outcome, $prevHash, $recordedAt);
                $canonicalPayload = $built['canonical'];
                $entryHash = $built['entry_hash'];

                $stmt = $pdo->prepare(<<<'SQL'
                    INSERT INTO ai_agt.action_journal (
                        id, account_id, company_id, gate_id, requester_actor_id, approver_actor_id,
                        approver_role_id, tool_name, payload_jcs_hash, decision, taint_escalated,
                        explicit_taint_ack, outcome, prev_hash, entry_hash, recorded_at
                    ) VALUES (
                        :id, :account_id, :company_id, :gate_id, :requester_actor_id, :approver_actor_id,
                        :approver_role_id, :tool_name, :payload_jcs_hash, :decision, :taint_escalated,
                        :explicit_taint_ack, :outcome::jsonb, :prev_hash, :entry_hash, pg_catalog.to_timestamp(:recorded_at)
                    )
                    SQL);
                $stmt->execute([
                    ':id' => $id,
                    ':account_id' => $accountId,
                    ':company_id' => $companyId,
                    ':gate_id' => $gateId,
                    ':requester_actor_id' => $canonicalPayload['requester_actor_id'],
                    ':approver_actor_id' => $canonicalPayload['approver_actor_id'],
                    ':approver_role_id' => $canonicalPayload['approver_role_id'],
                    ':tool_name' => $canonicalPayload['tool_name'],
                    ':payload_jcs_hash' => $canonicalPayload['payload_jcs_hash'],
                    ':decision' => $decision,
                    ':taint_escalated' => $canonicalPayload['taint_escalated'] ? 'true' : 'false',
                    ':explicit_taint_ack' => $canonicalPayload['explicit_taint_ack'] ? 'true' : 'false',
                    ':outcome' => json_encode($outcome, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                    ':prev_hash' => $prevHash,
                    ':entry_hash' => $entryHash,
                    ':recorded_at' => $recordedAt,
                ]);

                return [
                    'id' => $id,
                    'entry_hash' => $entryHash,
                    'prev_hash' => $prevHash,
                ];
            });
        }

        if ($this->writer !== null) {
            $prevHash = $this->readLastHash($accountId, $companyId);
            $built = $this->buildCanonicalEntry($id, $accountId, $companyId, $gateId, $entry, $decision, $outcome, $prevHash, $recordedAt);
            $persistedRow = $built['canonical'] + ['entry_hash' => $built['entry_hash']];
            ($this->writer)($persistedRow);

            return [
                'id' => $id,
                'entry_hash' => $built['entry_hash'],
                'prev_hash' => $prevHash,
            ];
        }

        throw new DomainProblem(
            category: ProblemCategory::Unavailable,
            errorCode: 'ai.action_journal_unavailable',
            detail: 'ActionJournal storage adapter is not configured.',
            httpStatusOverride: 503,
        );
    }

    /**
     * Reads immutable journal entries for a given `gate_id` within active company scope.
     *
     * @return list<array<string, mixed>>
     */
    #[\NoDiscard]
    public function listByGate(string $accountId, string $companyId, string $gateId): array
    {
        if ($this->pdo !== null) {
            return $this->runInTenantTx($this->pdo, $accountId, $companyId, static function (PDO $pdo) use ($accountId, $companyId, $gateId): array {
                $stmt = $pdo->prepare(<<<'SQL'
                    SELECT id, account_id, company_id, gate_id, requester_actor_id, approver_actor_id,
                           approver_role_id, tool_name, payload_jcs_hash, decision, taint_escalated,
                           explicit_taint_ack, outcome, prev_hash, entry_hash, recorded_at
                    FROM ai_agt.action_journal
                    WHERE account_id = :account_id AND company_id = :company_id AND gate_id = :gate_id
                    ORDER BY recorded_at ASC, id ASC
                    SQL);
                $stmt->execute([
                    ':account_id' => $accountId,
                    ':company_id' => $companyId,
                    ':gate_id' => $gateId,
                ]);
                /** @var list<array<string, mixed>> $rows */
                $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

                return $rows;
            });
        }

        if ($this->reader !== null) {
            return ($this->reader)($accountId, $companyId, $gateId);
        }

        throw new DomainProblem(
            category: ProblemCategory::Unavailable,
            errorCode: 'ai.action_journal_unavailable',
            detail: 'ActionJournal reader adapter is not configured.',
            httpStatusOverride: 503,
        );
    }

    private function readLastHash(string $accountId, string $companyId): ?string
    {
        if ($this->pdo !== null) {
            return $this->runInTenantTx($this->pdo, $accountId, $companyId, function (PDO $pdo) use ($accountId, $companyId): ?string {
                return $this->readLastHashOnPdo($pdo, $accountId, $companyId);
            });
        }

        if ($this->lastHashReader !== null) {
            return ($this->lastHashReader)($accountId, $companyId);
        }

        return null;
    }

    private function readLastHashOnPdo(PDO $pdo, string $accountId, string $companyId): ?string
    {
        $stmt = $pdo->prepare(<<<'SQL'
            SELECT entry_hash
            FROM ai_agt.action_journal
            WHERE account_id = :account_id AND company_id = :company_id
            ORDER BY recorded_at DESC, id DESC
            LIMIT 1
            SQL);
        $stmt->execute([
            ':account_id' => $accountId,
            ':company_id' => $companyId,
        ]);
        $value = $stmt->fetchColumn();

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * @param array<string, mixed> $entry
     * @param array<string, mixed> $outcome
     * @return array{canonical: array<string, mixed>, entry_hash: string}
     */
    private function buildCanonicalEntry(
        string $id,
        string $accountId,
        string $companyId,
        string $gateId,
        array $entry,
        string $decision,
        array $outcome,
        ?string $prevHash,
        int $recordedAt,
    ): array {
        $canonicalPayload = [
            'id' => $id,
            'account_id' => $accountId,
            'company_id' => $companyId,
            'gate_id' => $gateId,
            'requester_actor_id' => (string) ($entry['requester_actor_id'] ?? ''),
            'approver_actor_id' => (string) ($entry['approver_actor_id'] ?? ''),
            'approver_role_id' => (string) ($entry['approver_role_id'] ?? ''),
            'tool_name' => (string) ($entry['tool_name'] ?? ''),
            'payload_jcs_hash' => (string) ($entry['payload_jcs_hash'] ?? ''),
            'decision' => $decision,
            'taint_escalated' => (bool) ($entry['taint_escalated'] ?? false),
            'explicit_taint_ack' => (bool) ($entry['explicit_taint_ack'] ?? false),
            'outcome' => $outcome,
            'prev_hash' => $prevHash,
            'recorded_at' => $recordedAt,
        ];

        $entryHash = hash('sha256', $this->jcs->canonicalizeValue($canonicalPayload, zeroFloat: true));

        return [
            'canonical' => $canonicalPayload,
            'entry_hash' => $entryHash,
        ];
    }

    /**
     * Executes PDO work inside a short autonomous transaction with `SET LOCAL` tenant GUCs (`S04`/`S08`).
     *
     * @template T
     * @param Closure(PDO): T $operation
     * @return T
     */
    private function runInTenantTx(PDO $pdo, string $accountId, string $companyId, Closure $operation): mixed
    {
        $startedTx = false;
        if (! $pdo->inTransaction()) {
            $pdo->beginTransaction();
            $startedTx = true;
        }

        try {
            $gucStmt = $pdo->prepare(<<<'SQL'
                SELECT
                    pg_catalog.set_config('flexcrm.account_id', :account_id, true),
                    pg_catalog.set_config('flexcrm.active_company_id', :company_id, true)
                SQL);
            $gucStmt->execute([
                ':account_id' => $accountId,
                ':company_id' => $companyId,
            ]);
            $gucStmt->closeCursor();

            $result = $operation($pdo);

            if ($startedTx) {
                $pdo->commit();
            }

            return $result;
        } catch (Throwable $exception) {
            if ($startedTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }

            throw $exception;
        }
    }
}
