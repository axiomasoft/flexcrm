<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Application\Actions;

use FlexCrm\Modules\Entitlements\Application\Ports\DeadlinePort;
use FlexCrm\Modules\Entitlements\Application\Ports\SeatQuotaRepositoryPort;
use FlexCrm\Modules\Entitlements\Application\Quotas\QuotaCommandResult;
use FlexCrm\Modules\Entitlements\Application\Quotas\QuotaWireCommand;
use FlexCrm\Modules\Entitlements\Contracts\EntitlementProblem;
use FlexCrm\Modules\Entitlements\Domain\QuotaMetrics;

final readonly class ReleaseSeatAction
{
    public function __construct(private SeatQuotaRepositoryPort $repository) {}

    public function execute(QuotaWireCommand $command, DeadlinePort $deadline): QuotaCommandResult
    {
        $body = $command->payload;
        if (($body['metric_key'] ?? null) !== QuotaMetrics::SEAT_METRIC) {
            throw new EntitlementProblem('validation_failed', 422, 'Invalid quota request.');
        }
        if ($command->issuerCell !== 'crm') {
            throw new EntitlementProblem('entitlement_unverifiable', 403, 'The calling cell cannot perform this quota operation.');
        }
        $allowed = ['account_id', 'metric_key', 'seat_holder_id'];
        if (array_key_exists('allocation_ref', $body)) {
            $allowed[] = 'allocation_ref';
        }
        if (count($body) !== count($allowed) || array_diff(array_keys($body), $allowed) !== []) {
            throw new EntitlementProblem('validation_failed', 422, 'Invalid quota request.');
        }
        $holder = self::uuid($body['seat_holder_id'] ?? null);
        $allocation = array_key_exists('allocation_ref', $body) ? self::uuid($body['allocation_ref']) : null;
        if ($holder !== $command->actorId
            && !in_array($command->activeRoleSlug, ['company_owner', 'company_admin'], true)) {
            throw new EntitlementProblem('entitlement_unverifiable', 403, 'The caller cannot modify this seat.');
        }
        $key = $command->idempotencyKey ?? throw new EntitlementProblem('validation_failed', 422, 'Invalid quota request.');
        $deadline->statementTimeoutMs();

        return $this->repository->release(
            $command->accountId,
            $command->issuerCell,
            $command->operationId,
            $key,
            $holder,
            $allocation,
            $deadline,
        );
    }

    private static function uuid(mixed $value): string
    {
        if (!is_string($value) || preg_match('/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/', $value) !== 1
            || $value === '00000000-0000-0000-0000-000000000000') {
            throw new EntitlementProblem('validation_failed', 422, 'Invalid quota request.');
        }

        return $value;
    }
}
