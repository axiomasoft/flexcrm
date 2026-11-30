<?php

declare(strict_types=1);

namespace FlexChassis\Wire\Server;

use FlexChassis\Wire\WireError;
use FlexChassis\Wire\WireResult;
use Illuminate\Database\ConnectionInterface;
use InvalidArgumentException;
use LogicException;
use stdClass;

final readonly class WireCommandStore
{
    private string $table;

    public function __construct(string $schema, string $table, private bool $sharedControlDatabase)
    {
        if (preg_match('/\A[a-z_][a-z0-9_]{0,62}\z/', $schema) !== 1
            || preg_match('/\A[a-z][a-z0-9_]{0,48}_wire_commands\z/', $table) !== 1
        ) {
            throw new InvalidArgumentException('Invalid Wire command table identifier.');
        }
        $this->table = '"'.$schema.'"."'.$table.'"';
    }

    public function schemaSql(string $accountGuc): string
    {
        if (preg_match('/\A[a-z][a-z0-9_]{0,31}\.account_id\z/', $accountGuc) !== 1) {
            throw new InvalidArgumentException('Invalid Wire account GUC.');
        }
        $template = file_get_contents(__DIR__.'/../../database/schema/wire_commands_template.sql');
        if ($template === false) {
            throw new LogicException('Missing Wire commands schema template.');
        }

        return strtr($template, ['{{table}}' => $this->table, '{{account_guc}}' => $accountGuc]);
    }

    public function usesSharedControlDatabase(): bool
    {
        return $this->sharedControlDatabase;
    }

    public function lockKey(WireCall $call): string
    {
        $identity = [$this->table, $call->context->incarnation, $call->operation->name, $this->key($call)];
        if ($this->sharedControlDatabase) {
            $identity[] = $call->context->accountId;
        }

        return json_encode($identity, JSON_THROW_ON_ERROR);
    }

    public function tryLock(ConnectionInterface $db, WireCall $call): void
    {
        $this->requireTransaction($db);
        $row = $db->selectOne(
            'SELECT pg_catalog.pg_try_advisory_xact_lock(pg_catalog.hashtextextended(?, 6051)) AS acquired',
            [$this->lockKey($call)],
            false,
        );

        if (!$row instanceof stdClass || !in_array($row->acquired ?? null, [true, 't', 1, '1'], true)) {
            throw new CommandInProgressException();
        }
    }

    /** The kernel opens and binds the read-only session before calling this method. */
    public function observeReplay(ConnectionInterface $db, WireCall $call): ?WireResult
    {
        $this->requireTransaction($db);
        $row = $db->selectOne(
            "SELECT input_hash, subject_hash, response_status, response_data, response_revision
               FROM {$this->table}
              WHERE account_id = CAST(? AS uuid) AND incarnation = ? AND operation_name = ? AND idempotency_key = ?",
            $this->identity($call),
            false,
        );

        return $row === null ? null : $this->replay($row, $call);
    }

    public function remember(ConnectionInterface $db, WireCall $call, WireResult $result): void
    {
        $this->requireTransaction($db);
        $row = $db->selectOne(
            <<<SQL
                INSERT INTO {$this->table}
                    (account_id, incarnation, operation_name, idempotency_key, input_hash, subject_hash,
                     response_status, response_data, response_revision)
                VALUES (CAST(? AS uuid), ?, ?, ?, ?, ?, ?, CAST(? AS json), ?)
                ON CONFLICT (account_id, incarnation, operation_name, idempotency_key)
                    DO SELECT FOR NO KEY UPDATE
                RETURNING WITH (OLD AS prior) (prior.idempotency_key IS NULL) AS inserted,
                    input_hash, subject_hash, response_status, response_data, response_revision
                SQL,
            [
                ...$this->identity($call), $call->inputHash->value, $this->subjectHash($call), $result->status,
                $result->data === null ? null : json_encode($result->data, JSON_THROW_ON_ERROR), $result->revision,
            ],
            false,
        );

        if (!$row instanceof stdClass) {
            throw new LogicException('Wire command INSERT did not return its row.');
        }
        if (!in_array($row->inserted ?? null, [true, 't', 1, '1'], true)) {
            throw new WireReplayRace($this->replay($row, $call));
        }
    }

    private function replay(mixed $row, WireCall $call): WireResult
    {
        if (!$row instanceof stdClass || !is_string($row->subject_hash ?? null)
            || !is_string($row->input_hash ?? null) || !is_numeric($row->response_status ?? null)
        ) {
            throw new LogicException('Invalid stored Wire command.');
        }
        if (!hash_equals($row->subject_hash, $this->subjectHash($call))) {
            throw new WireError('idempotency_scope_mismatch', 409, 'The idempotency key is bound to another command scope.');
        }
        if (!hash_equals($row->input_hash, $call->inputHash->value)) {
            throw new WireError('idempotency_payload_mismatch', 409, 'The idempotency key is bound to a different payload.');
        }

        $raw = $row->response_data ?? null;
        $revision = $row->response_revision ?? null;
        if (($raw !== null && !is_string($raw)) || ($revision !== null && !is_numeric($revision))) {
            throw new LogicException('Invalid stored Wire response.');
        }

        $data = $raw === null ? null : json_decode($raw, flags: JSON_THROW_ON_ERROR);
        if ($data !== null && !$data instanceof stdClass) {
            throw new LogicException('Invalid stored Wire response data.');
        }

        return WireResult::applied(
            $data,
            (int) $row->response_status,
            $revision === null ? null : (int) $revision,
        )->asReplay();
    }

    /** @return list<string> */
    private function identity(WireCall $call): array
    {
        return [$call->context->accountId, $call->context->incarnation, $call->operation->name, $this->key($call)];
    }

    private function key(WireCall $call): string
    {
        return $call->idempotencyKey ?? throw new LogicException('The Wire operation has no idempotency key.');
    }

    private function subjectHash(WireCall $call): string
    {
        $claims = $call->context;

        return hash('sha256', json_encode([
            $call->operation->method, $call->operation->path, $claims->issuerCell, $claims->audienceCell,
            $claims->actorId, $claims->companyId, $claims->companyMode->value, $claims->activeRoleId, $claims->activeRoleSlug,
        ], JSON_THROW_ON_ERROR));
    }

    private function requireTransaction(ConnectionInterface $db): void
    {
        if ($db->transactionLevel() !== 1) {
            throw new LogicException('Wire command storage requires the bound root SQL transaction.');
        }
    }
}
