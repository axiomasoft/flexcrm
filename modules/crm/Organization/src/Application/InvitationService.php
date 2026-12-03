<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Application;

use Closure;
use FlexCrm\Modules\Organization\Application\Actions\AcceptInvitationAction;
use FlexCrm\Modules\Organization\Application\Actions\IssueInvitationAction;

final readonly class InvitationService
{
    public function __construct(
        private IssueInvitationAction $issueAction,
        private AcceptInvitationAction $acceptAction,
    ) {}

    /** @param array<string, mixed> $claims @param array<string, mixed> $input @return array<string, mixed> */
    public function issue(array $claims, string $operation, array $input): array
    {
        return $this->issueAction->execute($claims, $operation, $input);
    }

    /**
     * @param  array<string, mixed>  $claims
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $receipt
     * @return array{id: string, company_id: string, status: string, expires_at: string}
     */
    public function store(array $claims, array $input, array $receipt): array
    {
        return $this->issueAction->store($claims, $input, $receipt);
    }

    /**
     * @param  array<string, mixed>  $claims
     * @param  array<string, mixed>  $acceptance
     * @return array{account_id: string, company_id: string, org_user_id: string}
     */
    public function accept(array $claims, array $acceptance, ?Closure $remainingMs = null): array
    {
        return $this->acceptAction->execute($claims, $acceptance, $remainingMs);
    }

    public static function tokenHash(string $token): string
    {
        return IssueInvitationAction::tokenHash($token);
    }
}
