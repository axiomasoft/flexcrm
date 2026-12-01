<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Infrastructure\Recurrence;

use DateTime;
use DateTimeImmutable;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\Tasks\Application\Recurrence\Ports\RecurrenceDateExpander;
use FlexCrm\Modules\Tasks\Domain\Recurrence\FloatingRecurrence;
use InvalidArgumentException;
use RRule\RRule;

final class RRuleDateExpander implements RecurrenceDateExpander
{
    public function validate(FloatingRecurrence $rule): void
    {
        $this->makeRule($rule);
    }

    public function dates(FloatingRecurrence $rule): iterable
    {
        foreach ($this->makeRule($rule) as $date) {
            yield DateTimeImmutable::createFromInterface($date);
        }
    }

    private function makeRule(FloatingRecurrence $rule): RRule
    {
        if (!class_exists(RRule::class)) {
            throw new WireError('tsk_recurrence_unavailable', 503, 'The recurrence date engine is unavailable.');
        }

        $parts = $rule->parts + ['DTSTART' => DateTime::createFromImmutable($rule->anchor)];
        // An external date cap can coexist with COUNT. Apply that cap in the tick.
        if ($rule->until !== null && !isset($parts['COUNT'])) {
            $parts['UNTIL'] = DateTime::createFromImmutable($rule->until);
        }
        try {
            return new RRule($parts);
        } catch (InvalidArgumentException) {
            throw FloatingRecurrence::invalid();
        }
    }
}
