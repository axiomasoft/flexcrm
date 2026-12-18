<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Queries;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexCrm\Modules\Messenger\Application\Services\EntityDiscussions\EntityDiscussionMessages;
use FlexCrm\Modules\Messenger\Application\Services\MessengerMessages;
use FlexCrm\Modules\Messenger\Domain\EntityDiscussions\EntityReference;
use FlexCrm\Modules\Messenger\Domain\MessengerAccess;

final readonly class ReadChannelSendOutcomeQuery
{
    public function __construct(
        private MessengerMessages $messages,
        private EntityDiscussionMessages $discussions,
    ) {}

    #[\NoDiscard]
    public function execute(MessengerAccess $access, string|EntityReference $channel, string $key, ?string $cap = null, ?string $expectedChannel = null, bool $workspaceCompany = false): array
    {
        try {
            $access->require('messenger.channel.read');
            $result = $channel instanceof EntityReference
                ? $this->discussions->ownSendOutcome($access, $channel, $key, $cap, $expectedChannel, $workspaceCompany)
                : $this->messages->ownSendOutcome($access, $channel, $key);
        } catch (DomainProblem $problem) {
            if (!in_array($problem->httpStatus(), [403, 404], true)) {
                throw $problem;
            }
            $result = null;
        }

        return $result ?? throw new DomainProblem(ProblemCategory::NotFound, 'messenger.send_outcome_not_found', 'Send outcome not found.');
    }
}
