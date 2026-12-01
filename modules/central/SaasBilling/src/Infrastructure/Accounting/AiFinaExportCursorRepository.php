<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SaasBilling\Infrastructure\Accounting;

use Billium\Platform\Data\Accounting\AccountingSourceRecord;
use Closure;
use DomainException;
use FlexCrm\Modules\SaasBilling\Contracts\AiFinaExportPort;
use FlexCrm\Modules\SaasBilling\Domain\BillingScope;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use LogicException;

final readonly class AiFinaExportCursorRepository implements AiFinaExportPort
{
    public function __construct(private DatabaseManager $databases) {}

    public function ingest(
        BilliumAccountingMapperAdapter $mapper,
        AccountingSourceRecord $record,
        string $sourceEntityId,
        int $postingSeq,
    ): ?int {
        $scope = new BillingScope($record->installationRef, $record->sellerRef, $record->environment);

        return self::inScope($this->databases, $scope, static function (Connection $db, array $key) use (
            $mapper, $record, $sourceEntityId, $postingSeq,
        ): ?int {
            // Serialize allocation and commit order within one export stream.
            if ($db->scalar('SELECT pg_catalog.pg_try_advisory_xact_lock(pg_catalog.hashtextextended(?, 0))',
                [json_encode(['aifina-facts', $key], JSON_THROW_ON_ERROR)], false) !== true) {
                throw new DomainException('AiFina fact stream is busy. Retry ingestion.');
            }

            $facts = $db->table('billing.cp_aifina_facts')->where($key);
            $fact = $mapper->map($record, $sourceEntityId, $postingSeq, static function (string $ref) use ($facts): string {
                return (clone $facts)->where('native_fact_ref', $ref)->value('source_fact_ref')
                    ?? throw new DomainException('Referenced accounting fact has not been ingested.');
            });
            if ($fact === null) {
                return null;
            }

            $payload = json_encode($fact->toArray(), JSON_THROW_ON_ERROR);
            $existing = (clone $facts)->where('source_fact_ref', $fact->sourceFactRef)
                ->select('seq', 'native_fact_ref')->selectRaw('payload = CAST(? AS jsonb) AS identical', [$payload])->first();
            if ($existing !== null) {
                if (!$existing->identical || $existing->native_fact_ref !== $fact->nativeRef()) {
                    throw new DomainException('Accounting fact identity was replayed with a different payload.');
                }

                return (int) $existing->seq;
            }

            return (int) $facts->insertGetId($key + [
                'source_fact_ref' => $fact->sourceFactRef,
                'native_fact_ref' => $fact->nativeRef(),
                'payload' => $payload,
            ], 'seq');
        });
    }

    public function pull(BillingScope $scope, string $consumer, ?int $after, int $limit): array
    {
        if (($after !== null && $after < 0) || $limit < 1 || $limit > 500) {
            throw new \InvalidArgumentException('Invalid AiFina cursor page.');
        }

        return self::inScope($this->databases, $scope, static function (Connection $db, array $key) use (
            $consumer, $after, $limit,
        ): array {
            $cursor = self::cursor($db, $key, $consumer);
            $position = $cursor->lock('FOR UPDATE NOWAIT')->first();
            $after ??= (int) $position->last_acked_seq;
            if ($after > (int) $position->last_exported_seq) {
                throw new DomainException('Requested cursor is ahead of the exported stream.');
            }

            $rows = $db->table('billing.cp_aifina_facts')->where($key)->where('seq', '>', $after)
                ->orderBy('seq')->limit($limit)->get(['seq', 'source_fact_ref', 'payload']);
            $last = $rows->last();
            if ($last !== null && (int) $last->seq > (int) $position->last_exported_seq) {
                self::cursorQuery($db, $key, $consumer)->update([
                    'last_exported_seq' => $last->seq,
                    'last_fact_ref' => $last->source_fact_ref,
                    'updated_at' => $db->raw('clock_timestamp()'),
                ]);
            }

            return [
                'facts' => $rows->map(static fn (object $row): array => [
                    'seq' => (string) $row->seq,
                    'fact' => json_decode($row->payload, true, flags: JSON_THROW_ON_ERROR),
                ])->all(),
                'next_seq' => (string) ($last->seq ?? $after),
            ];
        });
    }

    public function acknowledge(BillingScope $scope, string $consumer, int $sequence): int
    {
        return self::inScope($this->databases, $scope, static function (Connection $db, array $key) use (
            $consumer, $sequence,
        ): int {
            $position = self::cursor($db, $key, $consumer)->lock('FOR UPDATE NOWAIT')->first();
            if ($sequence < 0 || $sequence > (int) $position->last_exported_seq) {
                throw new DomainException('Acknowledgement is outside the exported stream.');
            }
            $acked = (int) $position->last_acked_seq;
            if ($sequence <= $acked) {
                return $acked;
            }
            if (!$db->table('billing.cp_aifina_facts')->where($key)->where('seq', $sequence)->exists()) {
                throw new DomainException('Acknowledgement must reference an exported fact.');
            }

            self::cursorQuery($db, $key, $consumer)->update([
                'last_acked_seq' => $sequence,
                'updated_at' => $db->raw('clock_timestamp()'),
            ]);

            return $sequence;
        });
    }

    private static function cursor(Connection $db, array $key, string $consumer): Builder
    {
        if (!in_array($consumer, [self::PRIMARY_CONSUMER, self::PUSH_CONSUMER], true)) {
            throw new \InvalidArgumentException('Unknown AiFina consumer.');
        }
        $cursor = self::cursorQuery($db, $key, $consumer);
        if (!$cursor->exists()) {
            $cursor->insertOrIgnore($key + ['consumer_id' => $consumer]);
        }

        return $cursor;
    }

    private static function cursorQuery(Connection $db, array $key, string $consumer): Builder
    {
        return $db->table('billing.cp_aifina_export_cursors')->where($key + ['consumer_id' => $consumer]);
    }

    /** @internal Runs a repository operation under a trusted billing scope. */
    public static function inScope(DatabaseManager $databases, BillingScope $scope, Closure $operation): mixed
    {
        $db = $databases->connection('billing');
        if ($db->transactionLevel() !== 0) {
            throw new LogicException('AiFina requires a root scoped transaction.');
        }

        return $db->transaction(static function (Connection $db) use ($scope, $operation): mixed {
            $key = [
                'installation_ref' => $scope->installationRef,
                'seller_ref' => $scope->sellerRef,
                'environment' => $scope->environment,
            ];
            $db->statement("SET LOCAL lock_timeout = '250ms'");
            foreach ($key as $setting => $value) {
                $db->selectOne('SELECT pg_catalog.set_config(?, ?, true)', ['billium.'.$setting, $value], false);
            }

            return $operation($db, $key);
        });
    }
}
