<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Actions;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexCrm\Modules\Messenger\Application\Ports\ChannelRepository;
use FlexCrm\Modules\Messenger\Application\Ports\ChatGateway;
use FlexCrm\Modules\Messenger\Application\Ports\MessengerTransaction;
use FlexCrm\Modules\Messenger\Domain\MessengerAccess;
use FlexCrm\Modules\Messenger\Application\Ports\RecipientDirectory;
use FlexCrm\Modules\Messenger\Domain\CompanyDirectId;

final readonly class OpenDirectChannelHandler
{
    public function __construct(
        private RecipientDirectory $directory,
        private MessengerTransaction $transactions,
        private ChannelRepository $channels,
        private ChatGateway $chat,
    ) {}

    /** @return array<string, mixed> */
    public function handle(MessengerAccess $access, string $recipientId): array
    {
        $access->require('comms.messenger.enabled');
        $scope = $access->scope;
        if ($recipientId === $access->actorId) {
            throw new DomainProblem(ProblemCategory::Validation, 'messenger.direct_recipient_invalid', 'Cannot open a direct channel with self.');
        }

        $companies = $this->directory->companies($access, $recipientId);
        if ($companies === []) {
            throw new DomainProblem(ProblemCategory::Authorization, 'messenger.direct_recipient_denied', 'Direct recipient denied.');
        }

        if (!$access->crossCompanyDirectEnabled && !in_array($access->companyId, $companies, true)) {
            throw new DomainProblem(ProblemCategory::Authorization, 'messenger.cross_company_dm_disabled', 'Cross-company direct messaging is disabled.');
        }

        return $this->transactions->run($scope, function () use ($access, $recipientId): array {
            if ($access->crossCompanyDirectEnabled) {
                $id = $this->chat->openDirect($access->actorId, $recipientId);
                $this->channels->register($id, null, 'holding_dm', 'direct', $access->actorId);
            } else {
                $id = CompanyDirectId::forParticipants($access->companyId, $access->actorId, $recipientId);
                $this->channels->openCompanyDirect($access->companyId, $id, $access->actorId, $recipientId);
            }

            return $this->channels->forMember($id, $access->actorId)
                ?? throw new DomainProblem(ProblemCategory::Authorization, 'messenger.channel_access_denied', 'Channel access denied.');
        });
    }
}
