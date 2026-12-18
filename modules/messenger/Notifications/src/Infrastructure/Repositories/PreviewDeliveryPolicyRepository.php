<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Notifications\Infrastructure\Repositories;

use FlexCrm\Modules\Messenger\Domain\MessengerAccess;
use FlexCrm\Modules\Notifications\Application\Ports\Notifications;

final readonly class PreviewDeliveryPolicyRepository
{
    public function __construct(private Notifications $notifications) {}

    /** @return array{preference: ?object, muted: bool} */
    public function policyInputs(MessengerAccess $access, string $category, ?array $reference): array
    {
        $rows = array_column($this->notifications->preferences($access->scope), null, 'category');
        $mute = $reference === null ? null : $this->notifications->entitySubscription($access->scope, $reference['kind'], $reference['id']);

        return [
            'preference' => $rows[$category] ?? null,
            'muted' => $mute !== null && ($mute->digest_mode === 'off'
                || in_array($mute->state ?? null, ['subscribed_muted', 'unsubscribed_revoked'], true)),
        ];
    }
}
