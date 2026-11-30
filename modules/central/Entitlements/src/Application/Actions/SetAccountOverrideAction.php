<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Application\Actions;

use DateTimeImmutable;
use FlexCrm\Modules\Entitlements\Application\Ports\AccountOverrideRepositoryPort;
use FlexCrm\Modules\Entitlements\Domain\Limit;
use FlexCrm\Modules\Entitlements\Domain\TariffCatalog;
use InvalidArgumentException;

final readonly class SetAccountOverrideAction
{
    private const array ACTIONS = ['local_block', 'narrow_limit', 'replace_rule'];

    public function __construct(
        private AccountOverrideRepositoryPort $repository,
        private TariffCatalog $catalog,
    ) {}

    /** @param array<string, mixed>|null $value */
    public function execute(
        string $accountId,
        string $overrideKey,
        string $featureKey,
        string $action,
        DateTimeImmutable $from,
        ?DateTimeImmutable $until,
        int $revision,
        string $operationId,
        string $actorId,
        ?string $assignmentId = null,
        ?array $value = null,
    ): string {
        if (trim($overrideKey) === '' || trim($operationId) === '' || trim($actorId) === ''
            || $revision < 0 || !in_array($action, self::ACTIONS, true)
            || ($until !== null && $until <= $from)) {
            throw new InvalidArgumentException('Invalid account override parameters.');
        }
        if (isset($value['limit_minor']) && $value['limit_minor'] !== null) {
            $value['limit_minor'] = Limit::decimal($value['limit_minor']);
        }

        return $this->repository->applyOverride(
            $accountId,
            $overrideKey,
            $this->catalog->featureKey($featureKey),
            $action,
            $from,
            $until,
            $revision,
            $operationId,
            $actorId,
            $assignmentId,
            $value,
        );
    }

    public function revoke(
        string $accountId,
        string $overrideKey,
        DateTimeImmutable $from,
        ?DateTimeImmutable $until,
        int $revision,
        string $operationId,
        string $actorId,
        string $reason,
    ): string {
        if (trim($overrideKey) === '' || trim($operationId) === '' || trim($actorId) === ''
            || trim($reason) === '' || $revision < 0 || ($until !== null && $until <= $from)) {
            throw new InvalidArgumentException('Invalid account override revocation parameters.');
        }

        return $this->repository->revokeOverride(
            $accountId, $overrideKey, $from, $until, $revision, $operationId, $actorId, $reason,
        );
    }
}
