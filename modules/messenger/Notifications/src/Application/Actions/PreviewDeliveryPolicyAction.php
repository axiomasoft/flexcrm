<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Notifications\Application\Actions;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexCrm\Modules\Messenger\Application\Ports\EntityDiscussions\EntityAclAuthority;
use FlexCrm\Modules\Messenger\Domain\EntityDiscussions\EntityReference;
use FlexCrm\Modules\Messenger\Domain\MessengerAccess;
use FlexCrm\Modules\Notifications\Application\Dtos\PreviewDeliveryPolicyInput;
use FlexCrm\Modules\Notifications\Application\Services\NotificationDeliveryPolicy;
use FlexCrm\Modules\Notifications\Infrastructure\Repositories\PreviewDeliveryPolicyRepository;

final readonly class PreviewDeliveryPolicyAction
{
    public function __construct(
        private PreviewDeliveryPolicyRepository $repository,
        private NotificationDeliveryPolicy $policy,
        private EntityAclAuthority $authority,
        private UpdateNotificationPreferenceAction $updates,
    ) {}

    public function handle(MessengerAccess $access, PreviewDeliveryPolicyInput $input): array
    {
        $access->require('notifications.preferences.manage');
        if ($input->objectRef !== null) {
            $reference = new EntityReference($input->objectRef['kind'], $input->objectRef['id']);
            if (($this->authority->checkBatch($access, [$reference])[$reference->key()] ?? false) !== true) {
                throw new DomainProblem(ProblemCategory::Authorization, 'notifications.target_denied', 'Notification target unavailable.');
            }
        }
        ['preference' => $preference, 'muted' => $muted] = $this->repository->policyInputs($access, $input->category, $input->objectRef);
        if ($input->preset !== null) {
            $changes = $this->updates->validateChanges($input->preset);
            foreach ($changes as $change) {
                if ($change['category'] !== $input->category) {
                    continue;
                }
                $preference ??= (object) ['digest_mode' => 'instant', 'channel_modes' => new \stdClass(), 'quiet_hours_json' => null];
                $preference->channel_modes->{$change['channel']} = $change['mode'];
                if (array_key_exists('quiet_hours_json', $change)) {
                    $preference->quiet_hours_json = $change['quiet_hours_json'];
                }
            }
        }

        return $this->policy->decide($input->category, $input->channel, $input->time, $preference,
            $this->policy->available($input->channel), $muted);
    }
}
