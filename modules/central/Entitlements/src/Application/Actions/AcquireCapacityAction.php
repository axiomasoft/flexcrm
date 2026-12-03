<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Application\Actions;

use FlexCrm\Modules\Entitlements\Application\Ports\CapacityQuotaRepository;
use FlexCrm\Modules\Entitlements\Application\Ports\DeadlineClock;
use FlexCrm\Modules\Entitlements\Application\Quotas\QuotaCommandResult;
use FlexCrm\Modules\Entitlements\Application\Quotas\QuotaWireCommand;
use FlexCrm\Modules\Entitlements\Domain\Problems\EntitlementsProblems;
use FlexCrm\Modules\Entitlements\Domain\QuotaMetrics;

final readonly class AcquireCapacityAction
{
    public function __construct(private CapacityQuotaRepository $repository) {}

    public function execute(QuotaWireCommand $command, DeadlineClock $deadline): QuotaCommandResult
    {
        $body = $command->payload;
        $metric = $body['metric_key'] ?? null;
        if (!is_string($metric) || ($expectedIssuer = QuotaMetrics::issuerForCapacity($metric)) === null) {
            throw EntitlementsProblems::validationFailed('Invalid quota request.');
        }
        if ($command->issuerCell !== $expectedIssuer) {
            throw EntitlementsProblems::unverifiable('The calling cell cannot perform this quota operation.');
        }
        $allowed = ['account_id', 'metric_key', 'resource_id', $metric === 'org.companies.max' ? 'delta' : 'amount_minor'];
        if (count($body) !== count($allowed) || array_diff(array_keys($body), $allowed) !== []) {
            throw EntitlementsProblems::validationFailed('Invalid quota request.');
        }
        $resource = self::uuid($body['resource_id'] ?? null);
        $amount = $body['amount_minor'] ?? (($body['delta'] ?? null) === 1 ? '1' : null);
        if (!is_string($amount) || preg_match('/\A[1-9][0-9]{0,37}\z/', $amount) !== 1) {
            throw EntitlementsProblems::validationFailed('Invalid quota request.');
        }
        $key = $command->idempotencyKey ?? throw EntitlementsProblems::validationFailed('Invalid quota request.');
        $deadline->statementTimeoutMs();

        return $this->repository->acquire(
            $command->accountId,
            $command->issuerCell,
            $command->operationId,
            $key,
            $metric,
            $resource,
            $amount,
            $deadline,
        );
    }

    private static function uuid(mixed $value): string
    {
        if (!is_string($value) || preg_match('/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/', $value) !== 1
            || $value === '00000000-0000-0000-0000-000000000000') {
            throw EntitlementsProblems::validationFailed('Invalid quota request.');
        }

        return $value;
    }
}
