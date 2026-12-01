<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Infrastructure\ChatomBridge;

use KnowKit\Chatom\Domain\ConversationDenied;
use KnowKit\Domain\{CitationRef, Scope, SourceVersionId};

final readonly class AudienceVisibleFloor
{
    public function __construct(private AudienceAuthority $authority) {}

    /** @return list<SourceVersionId> */
    public function sourceVersions(Scope $scope): array
    {
        $grants = $this->authority->currentGrants($scope);
        if ($grants['participants'] === []) {
            throw new ConversationDenied();
        }
        $allowed = $this->keys($grants['initiator']);
        foreach ([$grants['bot'], ...array_values($grants['participants'])] as $grant) {
            $allowed = array_intersect_key($allowed, $this->keys($grant));
        }

        return array_values($allowed);
    }

    /** @param list<CitationRef> $citations */
    public function assertCitationsCurrent(Scope $scope, array $citations): void
    {
        $allowed = $this->keys($this->sourceVersions($scope));
        foreach ($citations as $citation) {
            $wire = $citation->toWire();
            if ($wire->get('tenantId') !== $scope->tenantId->value
                || !isset($allowed[$wire->get('sourceVersionId')])
                || !$this->authority->allowsCitation($scope, $citation)) {
                throw new ConversationDenied();
            }
        }
    }

    /** @param list<SourceVersionId> $versions @return array<string, SourceVersionId> */
    private function keys(array $versions): array
    {
        $keys = [];
        foreach ($versions as $version) {
            $keys[$version->value] = $version;
        }

        return $keys;
    }
}
