<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Infrastructure\AiBridge;

use AgenTools\Chatom\Data\SourceReference;
use AgenTools\Chatom\TranscriptNodes;
use InvalidArgumentException;

final class AgentReferenceNode
{
    /** @return array<string, mixed> */
    public function build(string $type, SourceReference $source, string $instance, ?int $revision = null): array
    {
        if (($type === 'ai-citation') !== ($revision !== null)) {
            throw new InvalidArgumentException('Citation nodes require an exact source revision.');
        }

        return match ($type) {
            'ai-citation' => TranscriptNodes::citation($source, $revision, $instance),
            'artifact-ref', 'action-ref' => TranscriptNodes::reference('agentools.'.$type, $source, $instance),
            default => throw new InvalidArgumentException('Unknown agent node type.'),
        };
    }
}
