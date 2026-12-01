<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Infrastructure\ChatomBridge;

use KnowKit\Chatom\Port\ConversationAnswerFactory;

interface ScopedConversationAnswers
{
    /** Install the supplied retrieval in GroundingEvidenceReader and preserve native invocation guards. */
    public function usingRetrieval(AudienceScopedRetrieval $retrieval): ConversationAnswerFactory;
}
