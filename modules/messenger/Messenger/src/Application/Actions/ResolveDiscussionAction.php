<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Actions;

use FlexCrm\Modules\Messenger\Application\Dtos\ResolveDiscussionInput;
use FlexCrm\Modules\Messenger\Application\Services\EntityDiscussions\EntityDiscussionMessages;
use FlexCrm\Modules\Messenger\Application\Services\MessengerMessages;
use FlexCrm\Modules\Messenger\Domain\EntityDiscussions\EntityReference;
use FlexCrm\Modules\Messenger\Domain\MessengerAccess;

final readonly class ResolveDiscussionAction
{
    public function __construct(
        private EntityDiscussionMessages $discussions,
        private MessengerMessages $messages,
    ) {}

    #[\NoDiscard]
    public function execute(MessengerAccess $access, ResolveDiscussionInput $input, ?string $cap = null): array
    {
        $access->require('comms.messenger.enabled');
        $access->require('messenger.channel.read');
        $type = $input->subject['type'];

        if ($type === 'channel') {
            return $this->messages->resolveChannel($access, $input->subject['id']) + $this->principalEpochs($access);
        }
        if ($type === 'tenant_company') {
            return $this->discussions->resolve($access, new EntityReference('company', $input->subject['id']), $cap, workspaceCompany: true)
                + $this->principalEpochs($access);
        }
        if (!in_array($type, EntityReference::TYPES, true)) {
            return ['space' => null, 'channelId' => null, 'mode' => 'disabled', 'capabilities' => [], 'accessEpoch' => null];
        }

        return $this->discussions->resolve($access, $input->entity(), $cap) + $this->principalEpochs($access);
    }
    private function principalEpochs(MessengerAccess $access): array
    {
        $claims = $access->wireClaims;
        if ($claims === null) {
            return [];
        }

        return ['principalAccessEpoch' => $claims['access_epoch'], 'roleRevision' => $claims['role_revision']];
    }

}
