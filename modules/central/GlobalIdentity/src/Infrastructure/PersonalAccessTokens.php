<?php

declare(strict_types=1);

namespace FlexCrm\Modules\GlobalIdentity\Infrastructure;

use FlexCrm\Modules\GlobalIdentity\Application\Actions\IssueAssertionAction;
use FlexCrm\Modules\GlobalIdentity\Application\Actions\IssuePersonalAccessTokenAction;
use FlexCrm\Modules\GlobalIdentity\Application\Actions\RevokePersonalAccessTokenAction;
use FlexCrm\Modules\GlobalIdentity\Application\Actions\ValidatePersonalAccessTokenAction;
use FlexCrm\Modules\GlobalIdentity\Application\Ports\PersonalAccessTokenRepositoryPort;

final readonly class PersonalAccessTokens
{
    public function __construct(
        private ValidatePersonalAccessTokenAction $validateAction,
        private IssuePersonalAccessTokenAction $issueAction,
        private PersonalAccessTokenRepositoryPort $tokens,
        private IssueAssertionAction $issueAssertionAction,
        private RevokePersonalAccessTokenAction $revokeAction,
    ) {}

    public function valid(FlexCrmPersonalAccessToken $token, bool $sanctumValid): bool
    {
        return $this->validateAction->execute(
            (string) $token->id,
            (string) $token->tokenable_id,
            (string) $token->account_id,
            (int) $token->issued_account_epoch,
            (string) $token->principal_type,
            is_array($token->abilities) ? $token->abilities : null,
            $token->expires_at?->timestamp,
            $token->revoked_at !== null,
            $sanctumValid,
        );
    }

    /**
     * @param  list<string>  $abilities
     * @return array<string, mixed>
     */
    public function issue(string $identity, string $account, string $company, string $role, string $name, array $abilities, int $ttl): array
    {
        return $this->issueAction->execute($identity, $account, $company, $role, $name, $abilities, $ttl);
    }

    /** @return list<array<string, mixed>> */
    public function list(string $identity, string $account): array
    {
        return $this->tokens->listByIdentityAndAccount($identity, $account);
    }

    /**
     * @param  array{kid: string, key: string}  $key
     * @return array{account_id: string, assertion: string, expires_in: int}
     */
    public function mint(string $identity, string $account, string $id, array $key): array
    {
        return $this->issueAssertionAction->forPersonalAccessToken($identity, $account, $id, $key);
    }

    public function revoke(string $identity, string $account, string $id, ?string $trace = null): void
    {
        $this->revokeAction->execute($identity, $account, $id, $trace);
    }
}
