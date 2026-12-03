<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Application\Actions;

use DateTimeImmutable;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Entitlements\Application\Ports\DeadlineClock;
use FlexCrm\Modules\Entitlements\Application\Ports\StorageGaugeRepository;
use FlexCrm\Modules\Entitlements\Application\Quotas\QuotaCommandResult;
use FlexCrm\Modules\Entitlements\Application\Quotas\QuotaWireCommand;
use FlexCrm\Modules\Entitlements\Application\Quotas\StorageSampleBatch;
use FlexCrm\Modules\Entitlements\Domain\Problems\EntitlementsProblems;
use FlexCrm\Modules\Entitlements\Domain\QuotaMetrics;
use InvalidArgumentException;

final readonly class RecordStorageGaugeAction
{
    private const string UUID_V7 = '/\A[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/';

    public function __construct(private StorageGaugeRepository $repository) {}

    public function execute(QuotaWireCommand $command, DeadlineClock $deadline): QuotaCommandResult
    {
        if ($command->issuerCell !== 'files') {
            throw EntitlementsProblems::unverifiable('The calling cell cannot perform this quota operation.');
        }
        $body = $command->payload;
        $fields = [
            'account_id', 'sampled_at', 'source_seq', 'active_window_id',
            'legal_hold_window_id', 'active_bytes_str', 'legal_hold_bytes_str',
        ];
        if (count($body) !== count($fields) || array_diff(array_keys($body), $fields) !== []
            || ($body['account_id'] ?? null) !== $command->accountId) {
            throw self::invalidSample();
        }
        $at = $body['sampled_at'] ?? null;
        if (!is_string($at) || preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}\.[0-9]{6}Z\z/', $at) !== 1) {
            throw self::invalidSample();
        }
        $eventAt = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s.uP', $at);
        if ($eventAt === false || $eventAt->format('Y-m-d\TH:i:s.u\Z') !== $at
            || !is_string($body['source_seq'] ?? null) || preg_match('/\A[1-9][0-9]{0,37}\z/', $body['source_seq']) !== 1) {
            throw self::invalidSample();
        }
        foreach ([$body['active_window_id'] ?? null, $body['legal_hold_window_id'] ?? null] as $window) {
            if (!is_string($window) || preg_match(self::UUID_V7, $window) !== 1) {
                throw self::invalidSample();
            }
        }
        $active = self::wireBytes($body['active_bytes_str'] ?? null);
        $held = self::wireBytes($body['legal_hold_bytes_str'] ?? null);
        $key = $command->idempotencyKey ?? throw self::invalidSample();

        $batch = new StorageSampleBatch(
            $command->accountId,
            $command->operationId,
            $key,
            $command->inputHash,
            $eventAt,
            $body['source_seq'],
            $body['active_window_id'],
            $body['legal_hold_window_id'],
            $active,
            $held,
        );
        $replayed = $this->repository->record($batch, $deadline);

        return new QuotaCommandResult(['recorded' => true], replayed: $replayed);
    }

    private static function wireBytes(mixed $value): string
    {
        try {
            return (string) QuotaMetrics::unsignedBytes($value);
        } catch (InvalidArgumentException) {
            throw self::invalidSample();
        }
    }

    private static function invalidSample(): DomainProblem
    {
        return EntitlementsProblems::validationFailed('Invalid storage sample.');
    }
}
