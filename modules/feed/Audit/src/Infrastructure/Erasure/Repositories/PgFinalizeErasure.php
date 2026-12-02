<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Infrastructure\Erasure\Repositories;

use FlexChassis\Kernel\Database\TenantSqlTransaction;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Runtime\FileSecrets;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexCrm\Modules\Audit\Application\Erasure\ErasureCellReceipt;
use FlexCrm\Modules\Audit\Application\Erasure\Ports\{ErasureAuditEvidence, FinalizeErasure};
use FlexCrm\Modules\Audit\Application\Erasure\Services\SubjectErasureOrchestrator;
use Illuminate\Database\ConnectionInterface;
use RuntimeException;

final readonly class PgFinalizeErasure implements FinalizeErasure
{
    public function __construct(
        private ConnectionInterface $db,
        private ErasureAuditEvidence $audit,
        private FileSecrets $secrets,
    ) {}

    public function complete(ScopeContext $scope, array $job, string $lease): array
    {
        $receipts = [];
        foreach (['messenger', 'files', 'ai'] as $cell) {
            $data = $job['cell_receipts_json'][$cell] ?? [];
            $receipt = new ErasureCellReceipt($data['operation_id'] ?? '', $data['status'] ?? '', $data['holds'] ?? []);
            if (!$receipt->terminal()) {
                throw new RuntimeException('Erasure has a nonterminal cell receipt.');
            }
            $receipts[$cell] = $receipt->toArray();
        }
        $spaces = $job['spaces_checked'] ?? [];
        sort($spaces, SORT_STRING);
        if ($job['phase'] !== 6 || $spaces !== SubjectErasureOrchestrator::REQUIRED_SPACES || $scope->actorId === null) {
            throw new RuntimeException('Erasure preflight or operator evidence is incomplete.');
        }
        $holds = array_merge($receipts['ai']['holds'], $receipts['files']['holds']);
        $outcome = $holds === [] ? 'completed' : 'completed_with_legal_holds';
        ['key' => $salt] = $this->secrets->key('erasure-subject-salt.json', 32);
        ['kid' => $kid, 'key' => $key] = $this->secrets->key('erasure-signing.json', 64, maximumBytes: 64);
        $hash = hash('sha256', $salt.$job['subject_id']);
        $erasedAt = gmdate(DATE_ATOM);
        $retainUntil = gmdate(DATE_ATOM, strtotime('+3 years'));
        $payload = (new JcsCanonicalizer())->canonicalize(json_encode([
            'erasure_job_id' => $job['id'],
            'subject_hash' => $hash,
            'outcome' => $outcome,
            'signing_key_id' => $kid,
            'spaces_checked' => $job['spaces_checked'],
            'cell_receipts' => $receipts,
            'held_artifacts' => $holds,
            'rkn179_act' => [
                'operator_identity_id' => $scope->actorId,
                'account_id' => $scope->accountId,
                'company_id' => $scope->scopeId,
                'subject_hash_sha256' => $hash,
                'legal_basis' => '152-ФЗ Art. 21 / RKN #179',
                'erasure_method' => $job['erasure_mode'],
                'affected_categories' => ['messages', 'feed', 'attachments', 'derived'],
                'spaces_checked' => $job['spaces_checked'],
                'erased_at' => $erasedAt,
                'retain_until' => $retainUntil,
            ],
            'rkn179_log_extract' => [
                'erasure_job_id' => $job['id'],
                'subject_hash_sha256' => $hash,
                'action' => 'audit.erasure.completed',
                'outcome' => $outcome,
                'recorded_at' => $erasedAt,
            ],
        ], JSON_THROW_ON_ERROR), zeroFloat: true);
        $signature = sodium_crypto_sign_detached($payload, $key);
        $auditId = $this->audit->appendRecord($scope, $job['id']);

        return TenantSqlTransaction::run($this->db, $scope, function () use ($scope, $job, $lease, $signature, $payload, $hash, $outcome, $auditId): array {
            $count = $this->db->table('comms.msg_erasure_jobs')->where('id', $job['id'])->where('phase', 6)
                ->where('lease_token', $lease)->whereRaw('lease_until > statement_timestamp()')
                ->update(['status' => $outcome, 'lease_token' => null, 'lease_until' => null]);
            if ($count !== 1) {
                throw new RuntimeException('Erasure finalization lease was lost.');
            }
            $anchor = $this->db->scalar(<<<'SQL'
                SELECT m.seal_seq
                FROM audit.sys_audit_log log
                JOIN audit.audit_merkle_members m ON m.event_id = log.id AND m.created_at = log.created_at
                JOIN audit.audit_merkle_roots r ON r.seal_seq = m.seal_seq
                WHERE log.id = ? AND log.operation_id = ? AND log.entity_id = ?
                    AND log.company_id = ? AND log.action = 'audit.erasure.completed'
                SQL, [$auditId, $job['id'], $job['id'], $scope->scopeId], false);
            if ($anchor === null) {
                throw new RuntimeException('The erasure audit record has not been anchored.');
            }
            $this->db->insert(<<<'SQL'
                INSERT INTO audit.sys_erasure_certificates (company_id, subject_hash_sha256, legal_basis, erasure_method,
                    affected_categories, operator_identity_id, merkle_anchor_seq)
                VALUES (?, decode(?, 'hex'), '152-ФЗ Art. 21 / RKN #179', ?,
                    ARRAY['messages','feed','attachments','derived'], ?, ?)
                SQL, [$scope->scopeId, $hash, $job['erasure_mode'], $scope->actorId, $anchor]);
            $receiptId = $this->db->scalar(<<<'SQL'
                INSERT INTO audit.sys_erasure_receipts
                    (account_id, company_id, erasure_job_id, subject_hash, outcome, canonical_payload_jcs, signature)
                VALUES (?, ?, ?, ?, ?, ?::jsonb, decode(?, 'hex')) RETURNING id
                SQL, [$scope->accountId, $scope->scopeId, $job['id'], $hash, $outcome, $payload, bin2hex($signature)], false);

            return array_replace($job, ['status' => $outcome, 'receipt_id' => $receiptId]);
        });
    }
}
