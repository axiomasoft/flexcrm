<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Domain;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexCrm\Modules\Feed\Contracts\FeedContext;
use FlexCrm\Modules\Feed\Contracts\FeedProblem;
use FlexCrm\Modules\Feed\Contracts\FeedUuid;

final readonly class FeedAccess implements FeedContext
{
    /** @param list<string> $capabilities
     * @param array<string, mixed>|null $wireClaims */
    public function __construct(public ScopeContext $scope, public array $capabilities, public ?array $wireClaims = null)
    {
        if (!$scope->verifyBinding || $scope->binding === null || $scope->gucPrefix !== 'flexcrm'
            || $scope->scopeGucNoun !== 'company' || $scope->scopeMode->isSystem()
            || !in_array('social', $scope->searchPath->schemas, true)
            || array_diff($scope->searchPath->schemas, ['comms', 'social', 'audit', 'integration', 'ext', 'pg_temp']) !== []
            || !in_array($scope->scopeId, $scope->visibleScopeIds, true)
            || $scope->actorId === null || $scope->activeRoleId === null) {
            throw new FeedProblem(403, 'feed-access-denied');
        }
        foreach ([$scope->accountId, $scope->actorId, $scope->activeRoleId, ...$scope->visibleScopeIds] as $id) {
            if (!FeedUuid::isCanonicalLower($id)) {
                throw new FeedProblem(403, 'feed-access-denied');
            }
        }
        if ($wireClaims !== null) {
            $expected = [
                'account_id' => $scope->accountId,
                'incarnation' => $scope->incarnation,
                'company_id' => $scope->scopeId,
                'company_mode' => $scope->scopeMode->value,
                'actor_id' => $scope->actorId,
                'active_role_id' => $scope->activeRoleId,
                'active_role_slug' => $scope->activeRoleSlug,
                'issuer_cell' => 'comms',
            ];
            foreach ($expected as $claim => $value) {
                if (($wireClaims[$claim] ?? null) !== $value) {
                    throw new FeedProblem(403, 'feed-access-denied');
                }
            }
        }
    }

    public function accountId(): string
    {
        return $this->scope->accountId;
    }

    public function companyId(): ?string
    {
        return $this->scope->scopeId;
    }

    public function actorId(): string
    {
        return (string) $this->scope->actorId;
    }

    public function isHoldingAll(): bool
    {
        return $this->scope->scopeMode === ScopeMode::HoldingAll;
    }

    public function require(string $capability): void
    {
        if (!in_array($capability, $this->capabilities, true)) {
            throw new FeedProblem(403, 'feed-access-denied');
        }
    }
}
