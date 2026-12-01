<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Infrastructure\ChatomBridge;

use Chatom\Actors\Data\ActorRef;
use Chatom\Agents\Data\AgentInvocation;
use KnowKit\Answer\Domain\{DependencyManifest, HistoryReadAttestation};
use KnowKit\Chatom\Domain\{AuthorizedHistory, ConversationBinding};
use KnowKit\Chatom\Port\ConversationAudience;

/** The native durable handler uses this port at entry, after generation and in its send guard. */
final readonly class FloorCheckedConversationAudience implements ConversationAudience
{
    public function __construct(private ConversationAudience $current, private AudienceVisibleFloor $floor) {}

    public function viewer(ConversationBinding $binding, AgentInvocation $invocation): ActorRef
    {
        return $this->current->viewer($binding, $invocation);
    }

    public function attest(ConversationBinding $binding, AgentInvocation $invocation, AuthorizedHistory $history): HistoryReadAttestation
    {
        return $this->current->attest($binding, $invocation, $history);
    }

    public function assertCurrent(ConversationBinding $binding, AgentInvocation $invocation, AuthorizedHistory $history,
        ?DependencyManifest $dependencies): void
    {
        $this->current->assertCurrent($binding, $invocation, $history, $dependencies);
        $dependencies?->requireScope($binding->hostScopeInputs);
        $this->floor->assertCitationsCurrent($binding->hostScopeInputs, $dependencies?->evidence ?? []);
    }
}
