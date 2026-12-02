<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Infrastructure\Repositories;

use FlexChassis\Kernel\Database\TransactionState;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\Audit\Application\Services\AuditMerkleVerifier;
use FlexCrm\Modules\Audit\Application\Ports\AuditArchiveCopy;
use Illuminate\Database\Connection;
use FlexCrm\Modules\Audit\Domain\AuditPartition;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

final readonly class PgAuditArchiveCopy implements AuditArchiveCopy
{
    public function __construct(private Connection $db, private AuditMerkleVerifier $verifier) {}

    public function copy(ScopeContext $scope, AuditPartition $partition, string $rowCount)
    {
        $binding = $scope->binding;
        if (TransactionState::isOpen($this->db) || !$scope->scopeMode->isSystem()
            || $binding === null || $binding->recoveryGeneration === null) {
            throw new RuntimeException('Archive COPY requires a verified maintenance scope outside an application transaction.');
        }

        $archive = tmpfile();
        if ($archive === false) {
            throw new RuntimeException('Unable to allocate private audit archive storage.');
        }

        try {
            $this->stream($scope, $partition, $rowCount, $archive);
            rewind($archive);

            return $archive;
        } catch (Throwable $error) {
            fclose($archive);

            throw $error;
        }
    }

    /** @param resource $archive */
    private function stream(ScopeContext $scope, AuditPartition $partition, string $rowCount, $archive): void
    {
        $process = $this->process($scope, $partition);
        $errors = tmpfile();
        if ($errors === false) {
            throw new RuntimeException('Unable to allocate audit process error storage.');
        }
        $zstd = proc_open(['zstd', '-q', '-T1', '-c'], [0 => ['pipe', 'r'], 1 => $archive, 2 => $errors], $pipes);
        fclose($errors);
        if (!is_resource($zstd)) {
            throw new RuntimeException('Unable to start audit archive compression.');
        }

        $buffer = '';
        $count = 0;
        try {
            $process->mustRun(function (string $type, string $chunk) use (&$buffer, &$count, $pipes): void {
                if ($type !== Process::OUT) {
                    return;
                }
                $lines = explode("\n", $buffer.$chunk);
                $buffer = array_pop($lines);
                if (strlen($buffer) > 400000) {
                    throw new RuntimeException('Oversized audit COPY row.');
                }
                foreach ($lines as $line) {
                    $row = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
                    $proof = $row['proof'];
                    unset($row['proof']);
                    $this->verifier->verify($row, $proof);
                    if (fwrite($pipes[0], $line."\n") !== strlen($line) + 1) {
                        throw new RuntimeException('Incomplete write to audit archive compressor.');
                    }
                    $count++;
                }
            });
            if ($buffer !== '' || (string) $count !== $rowCount) {
                throw new RuntimeException('Audit COPY row count does not match the finalized seal coverage.');
            }
        } finally {
            $process->stop(0);
            fclose($pipes[0]);
            $compressed = proc_close($zstd);
        }
        if ($compressed !== 0) {
            throw new RuntimeException('Audit archive compression failed.');
        }
    }

    private function process(ScopeContext $scope, AuditPartition $partition): Process
    {
        $config = $this->db->getConfig();
        $binding = $scope->binding ?? throw new RuntimeException('Missing archive tenant binding.');
        $fields = [
            'account' => $scope->accountId, 'protocol' => $binding->protocol, 'owner' => $binding->ownerId,
            'ref' => $binding->resourceRef, 'incarnation' => $binding->incarnation, 'recovery' => $binding->recoveryGeneration,
        ];
        $args = ['psql', '-X', '-q', '-w', '-v', 'ON_ERROR_STOP=1'];
        foreach ($fields as $key => $value) {
            array_push($args, '-v', "{$key}={$value}");
        }
        if (!in_array($config['username'] ?? null, ['feed_maintenance', 'comms_social_maintenance'], true)
            || !is_string($config['host'] ?? null) || !is_string($config['database'] ?? null)
            || str_contains($config['database'], '=') || str_starts_with($config['database'], 'postgres')) {
            throw new RuntimeException('Invalid audit COPY maintenance connection.');
        }
        $sql = <<<SQL
            BEGIN READ ONLY ISOLATION LEVEL REPEATABLE READ;
            SELECT current_user IN ('feed_maintenance', 'comms_social_maintenance') AND current_setting('server_version_num')::int >= 190000
                AND EXISTS (SELECT 1 FROM public.tenant_binding WHERE singleton AND protocol = :'protocol'
                    AND owner_id = :'owner' AND resource_ref = :'ref' AND incarnation = :'incarnation'
                    AND recovery_generation = :'recovery') AS admitted \\gset
            \\if :admitted
            SET LOCAL search_path TO pg_catalog, audit, ext, pg_temp;
            SET LOCAL flexcrm.account_id TO :'account';
            SET LOCAL flexcrm.company_mode TO 'system';
            SET LOCAL TIME ZONE 'UTC';
            COPY (SELECT a.id::text, a.seq::text, a.tx_id::text,
                to_char(a.created_at AT TIME ZONE 'UTC', 'YYYY-MM-DD"T"HH24:MI:SS.US"Z"') AS created_at,
                a.company_id::text, a.actor_json, a.action, a.entity_type, a.entity_id, a.before_diff, a.after_diff,
                a.operation_id, a.traceparent, a.redaction_version, encode(a.leaf_hash, 'hex') AS leaf_hash,
                encode(a.pii_diff_ciphertext, 'hex') AS pii_diff_ciphertext, a.pii_subject_key_id::text,
                jsonb_build_object('account_id', :'account'::text, 'partition_name', r.partition_name, 'tx_id_min', r.tx_id_min::text,
                    'tx_id_max', r.tx_id_max::text, 'seq_min', r.seq_min::text, 'seq_max', r.seq_max::text,
                    'leaf_count', r.leaf_count, 'merkle_root', encode(r.merkle_root, 'hex'),
                    'prev_chain_hash', encode(r.prev_chain_hash, 'hex'), 'chain_hash', encode(r.chain_hash, 'hex'),
                    'signing_key_id', r.signing_key_id, 'ed25519_signature', encode(r.ed25519_signature, 'hex'),
                    'leaf_index', m.leaf_index, 'inclusion_path', m.inclusion_path) AS proof
                FROM audit.{$partition->name} a
                JOIN audit.audit_merkle_members m ON (m.event_id, m.created_at) = (a.id, a.created_at)
                JOIN audit.audit_merkle_roots r ON r.seal_seq = m.seal_seq
                ORDER BY a.tx_id, a.seq) TO STDOUT WITH (FORMAT json);
            COMMIT;
            \\else
            SELECT 1 / 0;
            \\endif
            SQL;
        $process = new Process($args, env: [
            'PGHOST' => $config['host'], 'PGPORT' => (string) ($config['port'] ?? '5432'),
            'PGDATABASE' => $config['database'], 'PGUSER' => $config['username'],
            'PGPASSWORD' => (string) ($config['password'] ?? ''),
            'PGSSLMODE' => (string) ($config['sslmode'] ?? 'verify-full'),
            'PGCONNECT_TIMEOUT' => '5', 'PGSERVICE' => false, 'PGOPTIONS' => false,
        ], input: $sql, timeout: 1800);
        // Pump output incrementally. Symfony normally retains all stdout for later retrieval.
        $process->disableOutput();

        return $process;
    }
}
