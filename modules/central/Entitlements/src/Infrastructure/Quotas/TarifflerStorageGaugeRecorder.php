<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Infrastructure\Quotas;

use DateTimeImmutable;
use FlexChassis\Wire\Server\WireCall;
use FlexChassis\Wire\Signing\WireContext;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\Entitlements\Application\Ports\DeadlineClock;
use FlexCrm\Modules\Entitlements\Application\Quotas\StorageSampleBatch;
use FlexCrm\Modules\Entitlements\Domain\QuotaMetrics;
use FlexCrm\Modules\Entitlements\Infrastructure\Wire\WireDeadlineAdapter;
use Illuminate\Database\PostgresConnection;
use InvalidArgumentException;
use Tariffler\Core\Data\CommandEffect;
use Tariffler\Core\Data\CommandIdentity;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Database\CentralConnection;
use Tariffler\Core\Enums\CommandResultCode;
use Tariffler\Core\Storage\CommandJournal;
use Tariffler\Quotas\Data\GaugeSample;
use Tariffler\Quotas\Enums\GaugeSampleState;
use Tariffler\Quotas\Meters\StorageGauge;
use Throwable;

final readonly class TarifflerStorageGaugeRecorder
{
    public const string ACTIVE = QuotaMetrics::STORAGE_ACTIVE;
    public const string LEGAL_HOLD = QuotaMetrics::STORAGE_LEGAL_HOLD;

    public function __construct(private StorageGauge $gauge, private CommandJournal $journal) {}

    /** The caller has authenticated the sample supplier and verified its active account binding. */
    public function record(Ref $space, WireCall $call): bool
    {
        $samples = self::samples($call);
        $key = $call->idempotencyKey ?? throw new InvalidArgumentException('Missing sample key.');

        return $this->persistPair(
            $space,
            $call->context->accountId,
            $key,
            $call->inputHash->value,
            $samples,
            new WireDeadlineAdapter($call->deadline),
        );
    }

    public function recordBatch(Ref $space, StorageSampleBatch $batch, DeadlineClock $deadline): bool
    {
        $samples = [
            new GaugeSample(
                new Ref('flexcrm', self::ACTIVE, $batch->accountId),
                $batch->idempotencyKey,
                1,
                $batch->sampledAt,
                GaugeSampleState::Active,
                $batch->activeBytes,
                $batch->activeWindowId,
                self::partition($batch->accountId, self::ACTIVE, $batch->activeWindowId),
                $batch->sourceSeq,
            ),
            new GaugeSample(
                new Ref('flexcrm', self::LEGAL_HOLD, $batch->accountId),
                $batch->idempotencyKey,
                1,
                $batch->sampledAt,
                GaugeSampleState::Active,
                $batch->legalHoldBytes,
                $batch->legalHoldWindowId,
                self::partition($batch->accountId, self::LEGAL_HOLD, $batch->legalHoldWindowId),
                $batch->sourceSeq,
            ),
        ];

        return $this->persistPair($space, $batch->accountId, $batch->idempotencyKey, $batch->inputHash, $samples, $deadline);
    }

    /** @return array{GaugeSample, GaugeSample} */
    public static function samples(WireCall $call): array
    {
        $body = $call->payload();
        $fields = [
            'account_id', 'sampled_at', 'source_seq', 'active_window_id', 'legal_hold_window_id',
            'active_bytes_str', 'legal_hold_bytes_str',
        ];
        if (count(get_object_vars($body)) !== count($fields)
            || array_diff(array_keys(get_object_vars($body)), $fields) !== []
            || ($body->account_id ?? null) !== $call->context->accountId) {
            throw self::invalidSample();
        }
        $at = $body->sampled_at ?? null;
        if (!is_string($at) || preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}\.[0-9]{6}Z\z/', $at) !== 1) {
            throw self::invalidSample();
        }
        $eventAt = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s.uP', $at);
        if ($eventAt === false || $eventAt->format('Y-m-d\TH:i:s.u\Z') !== $at
            || !is_string($body->source_seq ?? null) || preg_match('/\A[1-9][0-9]{0,37}\z/', $body->source_seq) !== 1) {
            throw self::invalidSample();
        }
        foreach ([$body->active_window_id ?? null, $body->legal_hold_window_id ?? null] as $window) {
            if (!is_string($window) || preg_match(WireContext::UUID_V7, $window) !== 1) {
                throw self::invalidSample();
            }
        }
        $account = $call->context->accountId;
        $active = self::wireBytes($body->active_bytes_str ?? null);
        $held = self::wireBytes($body->legal_hold_bytes_str ?? null);
        $key = $call->idempotencyKey ?? throw self::invalidSample();

        return [
            new GaugeSample(
                new Ref('flexcrm', self::ACTIVE, $account), $key, 1, $eventAt, GaugeSampleState::Active,
                $active, $body->active_window_id, self::partition($account, self::ACTIVE, $body->active_window_id), $body->source_seq,
            ),
            new GaugeSample(
                new Ref('flexcrm', self::LEGAL_HOLD, $account), $key, 1, $eventAt, GaugeSampleState::Active,
                $held, $body->legal_hold_window_id, self::partition($account, self::LEGAL_HOLD, $body->legal_hold_window_id), $body->source_seq,
            ),
        ];
    }

    public static function assertUploadWithinLimit(mixed $activeBytes, mixed $requestedBytes, mixed $gibLimit): void
    {
        if (QuotaMetrics::exceedsStorageLimit($activeBytes, $requestedBytes, $gibLimit)) {
            throw new WireError('quota_exceeded', 402, 'The upload would exceed the active storage limit.');
        }
    }

    /** @param array{GaugeSample, GaugeSample} $samples */
    private function persistPair(
        Ref $space,
        string $account,
        string $key,
        string $inputHash,
        array $samples,
        DeadlineClock $deadline,
    ): bool {
        $source = new Ref('flexcrm', 'storage_sampler', $account);
        $deadline->statementTimeoutMs();
        $identity = new CommandIdentity(
            $space,
            $source,
            'record_storage_sample',
            $key,
            substr($inputHash, strlen('jcs-sha256-v1:')),
        );

        // Fence the entire pair before either independently committed series is written.
        // A retry after interruption replays the first sample and completes the second.
        $receipt = $this->journal->run($identity, static function (PostgresConnection $db) use ($deadline): CommandEffect {
            $timeout = $deadline->statementTimeoutMs();
            $db->selectOne("SELECT pg_catalog.set_config('statement_timeout', ?, true)", [$timeout.'ms'], false);

            return new CommandEffect();
        });
        if ($receipt->resultCode === CommandResultCode::IdempotencyConflict) {
            throw new WireError('idempotency_payload_mismatch', 409, 'The sample key already identifies another observation.');
        }
        if ($receipt->resultCode !== CommandResultCode::Succeeded) {
            throw new WireError('command_in_progress', 409, 'The sample command is in progress.', true, 1);
        }

        $replayed = $receipt->replayed;
        $db = CentralConnection::database();
        $previousTimeout = (string) $db->scalar("SELECT pg_catalog.current_setting('statement_timeout')", [], false);
        try {
            foreach ($samples as $sample) {
                $timeout = $deadline->statementTimeoutMs();
                $db->selectOne("SELECT pg_catalog.set_config('statement_timeout', ?, false)", [$timeout.'ms'], false);
                $recorded = $this->gauge->recordGauge($space->externalId, $source, $sample);
                $replayed = $replayed && !$recorded;
            }
        } finally {
            if ($db->transactionLevel() === 0) {
                try {
                    $db->selectOne("SELECT pg_catalog.set_config('statement_timeout', ?, false)", [$previousTimeout], false);
                } catch (Throwable) {
                    // Best-effort restore when the underlying connection has already failed.
                }
            }
        }

        return $replayed;
    }

    private static function partition(string $account, string $metric, string $window): string
    {
        return $account.':'.$metric.':'.$window;
    }

    private static function wireBytes(mixed $value): string
    {
        try {
            return (string) QuotaMetrics::unsignedBytes($value);
        } catch (InvalidArgumentException) {
            throw self::invalidSample();
        }
    }

    private static function invalidSample(): WireError
    {
        return new WireError('validation_failed', 422, 'Invalid storage sample.');
    }
}
