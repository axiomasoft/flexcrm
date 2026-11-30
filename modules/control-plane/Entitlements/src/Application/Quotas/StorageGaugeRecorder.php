<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Application\Quotas;

use Brick\Math\BigDecimal;
use Brick\Math\BigInteger;
use DateTimeImmutable;
use FlexChassis\Wire\Client\WireDeadlineBudget;
use FlexChassis\Wire\Server\WireCall;
use FlexChassis\Wire\Signing\WireContext;
use FlexChassis\Wire\WireError;
use Illuminate\Database\PostgresConnection;
use InvalidArgumentException;
use Tariffler\Core\Data\CommandEffect;
use Tariffler\Core\Data\CommandIdentity;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Enums\CommandResultCode;
use Tariffler\Core\Storage\CommandJournal;
use Tariffler\Quotas\Data\GaugeSample;
use Tariffler\Quotas\Enums\GaugeSampleState;
use Tariffler\Quotas\Meters\StorageGauge;

final readonly class StorageGaugeRecorder
{
    public const string ACTIVE = 'storage.active_bytes';
    public const string LEGAL_HOLD = 'storage.legal_hold_bytes';

    public function __construct(private StorageGauge $gauge, private CommandJournal $journal) {}

    /** The caller has authenticated the sample supplier and verified its active account binding. */
    public function record(Ref $space, WireCall $call): bool
    {
        $account = $call->context->accountId;
        $source = new Ref('flexcrm', 'storage_sampler', $account);
        $samples = self::samples($call);
        $call->deadline->statementTimeoutMs();
        $identity = new CommandIdentity(
            $space, $source, 'record_storage_sample', $call->idempotencyKey ?? throw new InvalidArgumentException('Missing sample key.'),
            substr($call->inputHash->value, strlen('jcs-sha256-v1:')),
        );

        // Fence the entire pair before either independently committed series is written.
        // A retry after interruption replays the first sample and completes the second.
        $receipt = $this->journal->run($identity, static function (PostgresConnection $db) use ($call): CommandEffect {
            $timeout = $call->deadline->statementTimeoutMs();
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
        foreach ($samples as $sample) {
            $call->deadline->statementTimeoutMs();
            $recorded = $this->gauge->recordGauge($space->externalId, $source, $sample);
            $replayed = $replayed && !$recorded;
        }

        return $replayed;
    }

    /** @return array{GaugeSample, GaugeSample} */
    public static function samples(WireCall $call): array
    {
        $body = $call->payload();
        $fields = ['account_id', 'sampled_at', 'source_seq', 'active_window_id', 'legal_hold_window_id',
            'active_bytes_str', 'legal_hold_bytes_str'];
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
            new GaugeSample(new Ref('flexcrm', self::ACTIVE, $account), $key, 1, $eventAt, GaugeSampleState::Active,
                $active, $body->active_window_id, self::partition($account, self::ACTIVE, $body->active_window_id), $body->source_seq),
            new GaugeSample(new Ref('flexcrm', self::LEGAL_HOLD, $account), $key, 1, $eventAt, GaugeSampleState::Active,
                $held, $body->legal_hold_window_id, self::partition($account, self::LEGAL_HOLD, $body->legal_hold_window_id), $body->source_seq),
        ];
    }

    private static function partition(string $account, string $metric, string $window): string
    {
        return $account.':'.$metric.':'.$window;
    }

    public static function assertUploadWithinLimit(mixed $activeBytes, mixed $requestedBytes, mixed $gibLimit): void
    {
        $total = self::bytes($activeBytes)->plus(self::bytes($requestedBytes));
        if ($gibLimit === null) {
            return;
        }
        if (!is_string($gibLimit) || preg_match('/\A(?:0|[1-9][0-9]{0,37})(?:\.[0-9]{1,8})?\z/', $gibLimit) !== 1) {
            throw new InvalidArgumentException('The storage limit must be an exact GiB quantity.');
        }
        if (BigDecimal::of($total)->isGreaterThan(BigDecimal::of($gibLimit)->multipliedBy('1073741824'))) {
            throw new WireError('quota_exceeded', 402, 'The upload would exceed the active storage limit.');
        }
    }

    private static function wireBytes(mixed $value): string
    {
        try {
            return (string) self::bytes($value);
        } catch (InvalidArgumentException) {
            throw self::invalidSample();
        }
    }

    private static function bytes(mixed $value): BigInteger
    {
        if (!is_string($value) || preg_match('/\A(?:0|[1-9][0-9]{0,37})\z/', $value) !== 1) {
            throw new InvalidArgumentException('Byte counts must be unsigned decimal strings.');
        }

        return BigInteger::of($value);
    }

    private static function invalidSample(): WireError
    {
        return new WireError('validation_failed', 422, 'Invalid storage sample.');
    }
}
