<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Recurrence\Services;

use DateTimeImmutable;
use FlexCrm\Modules\Tasks\Application\Recurrence\Ports\RecurrenceRepository;
use FlexCrm\Modules\Tasks\Domain\Wakeup\WakeupSchedule;
use FlexCrm\Modules\Tasks\Domain\Wakeup\WakeupTypeRegistry;
use Illuminate\Database\ConnectionInterface;
use LogicException;

final readonly class RecurrenceWakeupScheduler
{
    public const string ENTITY = 'tsk.recurrence_rule';

    public function __construct(private RecurrenceRepository $rules) {}

    public function schedule(
        ConnectionInterface $db,
        string $company,
        string $ruleId,
        int $version,
        DateTimeImmutable $dueAt,
        string $tick,
    ): void {
        $id = $this->rules->schedule($db, $company, new WakeupSchedule(
            WakeupTypeRegistry::RecurrenceMaterialize,
            $ruleId.':'.$version.':'.$tick,
            self::ENTITY,
            $ruleId,
            $dueAt,
            (object) ['rule_version' => $version],
        ));
        if ($id === '') {
            throw new LogicException('Recurrence wakeup scheduling requires an ID.');
        }
    }
}
