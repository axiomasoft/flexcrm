<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Collab\Infrastructure\Vaulter;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\Collab\Application\Token\Actions\IssueCollaborationTokenAction as LegacyIssueCollaborationTokenAction;
use FlexCrm\Modules\Collab\Domain\Problems\CollabProblems;
use FlexCrm\Modules\Collab\Domain\Token\CollaborationTokenIssuer;
use Illuminate\Contracts\Auth\Access\Authorizable;

final readonly class VaulterCollaborationTokenIssuer implements CollaborationTokenIssuer
{
    public function __construct(private LegacyIssueCollaborationTokenAction $issue) {}

    public function issue(ScopeContext $scope, object $actor, string $nodeId): array
    {
        if (!$actor instanceof Authorizable) {
            throw CollabProblems::fromCode('files_scope_required', 403, detail: 'Files request scope is required.');
        }

        return $this->issue->execute($scope, $actor, $nodeId)->toArray();
    }
}
