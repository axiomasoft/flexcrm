<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Infrastructure\ChatomBridge;

use Chatom\Messages\Contracts\ViewerMessageReader;
use KnowKit\Answer\Domain\CancellationToken;
use KnowKit\Answer\Port\InvocationLedger;
use KnowKit\Application\Retrieval;
use KnowKit\Chatom\{ChatomHistoryHydrator, ChatomReplyBoundary, ChatomReplyMapper, ConversationRouteGuard, KnowKitDurableAgentHandler};
use KnowKit\Chatom\Domain\HandlerConfiguration;
use KnowKit\Chatom\Port\ConversationAudience;
use KnowKit\Port\Clock;

final readonly class ChatomAnswerRuntime
{
    public function __construct(private AudienceVisibleFloor $floor) {}

    public function handler(
        HandlerConfiguration $configuration,
        ConversationRouteGuard $routes,
        ViewerMessageReader $history,
        ConversationAudience $audience,
        Retrieval $retrieval,
        ScopedConversationAnswers $answers,
        InvocationLedger $ledger,
        ChatomReplyBoundary $boundary,
        CancellationToken $cancellation,
        Clock $clock,
    ): KnowKitDurableAgentHandler {
        $audience = new FloorCheckedConversationAudience($audience, $this->floor);

        return new KnowKitDurableAgentHandler(
            $configuration,
            $routes,
            new ChatomHistoryHydrator($history, $audience, $clock),
            $audience,
            $answers->usingRetrieval(new AudienceScopedRetrieval($retrieval, $this->floor)),
            $ledger,
            new ChatomReplyMapper(),
            $boundary,
            $cancellation,
        );
    }
}
