<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Template\Services;

use DateTimeImmutable;
use FlexCrm\Modules\Tasks\Domain\Template\BusinessCalendarContract;
use FlexCrm\Modules\Tasks\Domain\Template\TemplateNode;

final readonly class TemplateSchedule
{
    public function __construct(private BusinessCalendarContract $calendar) {}

    /** @return array{DateTimeImmutable, DateTimeImmutable} */
    public function dates(TemplateNode $node, DateTimeImmutable $anchor): array
    {
        return [
            $this->offset($anchor, $node->startOffset, $node->calendarMode),
            $this->offset($anchor, $node->dueOffset, $node->calendarMode),
        ];
    }

    private function offset(DateTimeImmutable $anchor, int $minutes, string $mode): DateTimeImmutable
    {
        $target = $anchor->modify(sprintf('%+d minutes', $minutes));
        if ($mode === 'calendar') {
            return $target;
        }

        $direction = $minutes < 0 ? '-1 day' : '+1 day';
        $days = (int) $anchor->setTime(0, 0)->diff($target->setTime(0, 0))->format('%a');
        $day = $anchor;
        while (!$this->calendar->isBusinessDay($day)) {
            $day = $day->modify($direction);
        }
        while ($days > 0) {
            $day = $day->modify($direction);
            if ($this->calendar->isBusinessDay($day)) {
                $days--;
            }
        }

        return $target->setDate((int) $day->format('Y'), (int) $day->format('n'), (int) $day->format('j'));
    }
}
