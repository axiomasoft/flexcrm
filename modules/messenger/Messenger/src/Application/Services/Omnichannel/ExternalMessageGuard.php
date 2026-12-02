<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Services\Omnichannel;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexCrm\Modules\Messenger\Domain\Omnichannel\OmnichannelMessageKind;
use Psr\Log\LoggerInterface;

final readonly class ExternalMessageGuard
{
    public function __construct(private LoggerInterface $logger) {}

    public function enforce(mixed $metadata): void
    {
        $value = is_array($metadata) ? ($metadata['message_kind'] ?? null) : null;
        $kind = is_string($value) ? OmnichannelMessageKind::tryFrom($value) : null;
        if ($kind === null || !$kind->canEgress() || ($metadata['visibility'] ?? null) !== 'external'
            || ($metadata['egress_eligible'] ?? null) !== true
            || !is_array($metadata['content'] ?? null) || ($metadata['content']['kind'] ?? null) !== $kind->metadata()['content']['kind']) {
            $this->logger->critical('P1 omnichannel outbound classification rejected');
            throw new DomainProblem(ProblemCategory::Validation, 'messenger.omnichannel_egress_forbidden', 'Omnichannel outbound classification rejected.');
        }
    }
}
