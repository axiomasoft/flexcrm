<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Notifications\Application\Services;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\Notifications\Application\Ports\Notifications;
use FlexCrm\Modules\Notifications\Contracts\DigestMailer;

final readonly class DigestFlushWorker
{
    public function __construct(private Notifications $notifications, private DigestMailer $mailer) {}

    public function handle(ScopeContext $scope): int
    {
        $items = $this->notifications->dueDigest($scope);
        if ($items === []) {
            return 0;
        }

        $this->mailer->deliver($scope->accountId, $items[0]->recipient_id, $items);

        return $this->notifications->markEmailed($scope, $items);
    }
}
