<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Notifications\Application\Actions;

use FlexCrm\Modules\Notifications\Application\Ports\Notifications;
use FlexCrm\Modules\Notifications\Domain\NotificationInput;
use InvalidArgumentException;
use stdClass;

final readonly class DispatchNotificationBatchHandler
{
    public function __construct(private Notifications $notifications) {}

    /** @param list<stdClass> $batch */
    public function handle(?string $company, array $batch, bool $publishRealtime = true): int
    {
        if (!array_is_list($batch) || $batch === [] || count($batch) > 500) {
            throw new InvalidArgumentException('A notification batch must contain 1 to 500 items.');
        }
        $items = array_map(static function (mixed $item): NotificationInput {
            if (!$item instanceof stdClass) {
                throw new InvalidArgumentException('Expected a notification object.');
            }

            return NotificationInput::from((array) $item);
        }, $batch);
        usort($items, static fn (NotificationInput $left, NotificationInput $right): int => [$left->recipient, $left->source]
            <=> [$right->recipient, $right->source]);

        $accepted = 0;
        foreach ($items as $item) {
            if ($this->notifications->stage($company, $item, $publishRealtime)) {
                ++$accepted;
            }
        }

        return $accepted;
    }
}
