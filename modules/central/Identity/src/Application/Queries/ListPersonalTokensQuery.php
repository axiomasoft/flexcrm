<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Identity\Application\Queries;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Identity\Application\Ports\PersonalAccessTokenRepository;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

final readonly class ListPersonalTokensInput
{
    public function __construct(
        public int $limit = 50,
    ) {}
}

final readonly class PersonalTokenSummaryItem
{
    public function __construct(
        public string $tokenId,
        public string $label,
        public string $expiresAtIso,
        public bool $isRevoked,
    ) {}
}

final readonly class ListPersonalTokensOutput
{
    /**
     * @param list<PersonalTokenSummaryItem> $tokens
     */
    public function __construct(
        public array $tokens,
        public int $totalCount,
    ) {}
}

#[Operation(
    id: 'identity.tokens.list',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    transactional: false,
    summary: 'List personal access token metadata (never secrets) for the authenticated actor.',
)]
#[ExposeMcp(
    name: 'identity_list_personal_tokens',
    description: 'List active and revoked personal access token metadata (token hashes and secrets are never returned).',
    readOnlyHint: true,
)]
#[RequiresPermission('identity.token.view')]
#[RequiresEntitlement(featureKey: 'ai.mcp.enabled', appSlot: 'plan:base')]
final readonly class ListPersonalTokensQuery
{
    public function __construct(
        private ?PersonalAccessTokenRepository $tokens = null,
    ) {}

    #[\NoDiscard]
    public function execute(ListPersonalTokensInput $in, OperationContext $ctx): ListPersonalTokensOutput
    {
        if ($this->tokens === null) {
            throw new DomainProblem(
                category: ProblemCategory::Internal,
                errorCode: 'identity.token_repository_unbound',
                detail: 'Personal access token repository is not bound in the current runtime context.',
            );
        }

        $limit = max(1, min(100, $in->limit));
        $rows = $this->tokens->listByIdentityAndAccount($ctx->actorUserId->value, $ctx->accountId->value, $limit);
        $items = [];
        foreach ($rows as $row) {
            $tokenId = is_string($row['id'] ?? null) ? $row['id'] : (string) ($row['token_id'] ?? '');
            $label = is_string($row['name'] ?? null) ? $row['name'] : (string) ($row['label'] ?? '');
            $expiresAt = is_string($row['expires_at'] ?? null) ? $row['expires_at'] : '';
            $revokedAt = $row['revoked_at'] ?? null;
            $items[] = new PersonalTokenSummaryItem(
                tokenId: $tokenId,
                label: $label,
                expiresAtIso: $expiresAt,
                isRevoked: $revokedAt !== null && $revokedAt !== '',
            );
        }

        return new ListPersonalTokensOutput(
            tokens: $items,
            totalCount: count($items),
        );
    }
}
