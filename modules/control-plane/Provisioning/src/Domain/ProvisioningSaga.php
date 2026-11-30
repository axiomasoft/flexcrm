<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Provisioning\Domain;

use LogicException;

final readonly class ProvisioningSaga
{
    public const int MAX_ATTEMPTS = 3;
    public const int LEASE_SECONDS = 300;
    public const int HEARTBEAT_SECONDS = 60;

    public function __construct(
        public string $id,
        public string $accountId,
        public SagaState $state,
        public int $attempt,
        public ?string $leaseOwner,
        public array $payload,
        public string $createdAt = '',
        public bool $alerted = false,
        public ?string $lastErrorCode = null,
    ) {}

    public static function fromRow(object $row): self
    {
        return new self(
            $row->id, $row->account_id, SagaState::from($row->state), (int) $row->attempt_count, $row->lease_owner,
            json_decode($row->payload_json, true, flags: JSON_THROW_ON_ERROR),
            $row->created_at, $row->alerted_at !== null, $row->last_error_code,
        );
    }

    public function assertTransition(SagaState $next): void
    {
        if (!$this->state->allows($next)) {
            throw new LogicException('Invalid provisioning saga transition.');
        }
    }

    public static function assertUnactivated(object $account): void
    {
        if ($account->activated_at !== null || $account->status !== 'provisioning') {
            throw new ActivatedDatabaseDropForbiddenException('Account is ineligible for unactivated database compensation.');
        }
    }

    public function cleanupState(): SagaState
    {
        return $this->attempt < self::MAX_ATTEMPTS ? SagaState::RetryCleanup : SagaState::Compensating;
    }

    public function backoffSeconds(): int
    {
        return 15 * (1 << max(0, $this->attempt - 1));
    }
}

final class ActivatedDatabaseDropForbiddenException extends LogicException {}
