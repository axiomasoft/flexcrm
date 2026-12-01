<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Infrastructure\ChatomBridge;

use KnowKit\Domain\{CitationRef, Scope, SourceVersionId};

interface AudienceAuthority
{
    /**
     * Resolve the active-role initiator, bot and complete current channel audience from
     * the trusted host scope. Throw on missing membership, role, binding or ACL facts.
     * Each grant contains immutable source version IDs.
     *
     * @return array{initiator: list<SourceVersionId>, bot: list<SourceVersionId>, participants: non-empty-array<string, list<SourceVersionId>>}
     */
    public function currentGrants(Scope $scope): array;

    /** Check the exact citation's current source revision and live ACL. */
    public function allowsCitation(Scope $scope, CitationRef $citation): bool;
}
