<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Tests\Integration;

use DateTimeImmutable;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Runtime\TenantSqlGuard;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Sales\Contracts\TimelineEntryDto;
use FlexCrm\Modules\Sales\Domain\Timeline\TimelineTarget;
use FlexCrm\Modules\Sales\Domain\Timeline\TimelineVisibility;
use FlexCrm\Modules\Sales\Infrastructure\Persistence\Repositories\TimelineWriter;
use Illuminate\Database\PostgresConnection;

require_once __DIR__.'/CrmTimelinePostgresTestCase.php';

final class SingleWritePathTimelineTest extends CrmTimelinePostgresTestCase
{
    public function testCommsRoleCannotWriteTimeline(): void
    {
        $pdo = self::admin();
        $pdo->beginTransaction();
        try {
            $pdo->exec('SET LOCAL ROLE comms_social_runtime');
            $this->expectSqlState($pdo, '42501', fn () => $pdo->exec('INSERT INTO crm.crm_timeline DEFAULT VALUES'));
        } finally {
            $pdo->rollBack();
        }
    }

    public function testOnlyNotesAreEditableAndEventReplayKeepsOriginalEntry(): void
    {
        $this->transaction(function (PostgresConnection $db, TenantSqlGuard $guard): void {
            $writer = new TimelineWriter($guard);
            $target = new TimelineTarget('deal', UuidV7::generate());
            $event = new TimelineEntryDto($this->companyA, new DateTimeImmutable(), 'tsk.updated', TimelineVisibility::Record,
                'crm', [$target], $this->actor, UuidV7::generate());
            $entry = $writer->append($db, $event);
            self::assertSame($entry->id, $writer->append($db, $event)->id);
            try {
                $writer->editNote($db, $this->companyA, $target, $entry->id, $this->actor, TimelineVisibility::allowed(false), 'Forbidden');
                self::fail('Editing a non-note must fail.');
            } catch (DomainProblem $error) {
                self::assertSame(403, $error->httpStatus());
                self::assertSame('sales.timeline_entry_not_editable', $error->errorCode);
            }
            $note = $writer->append($db, new TimelineEntryDto($this->companyA, new DateTimeImmutable(), 'note',
                TimelineVisibility::Record, 'crm', [$target], $this->actor, body: 'Initial'));
            $writer->editNote($db, $this->companyA, $target, $note->id, $this->actor, TimelineVisibility::allowed(false), 'Edited');
            self::assertSame('Edited', $db->scalar('SELECT body FROM crm.crm_timeline WHERE id = ?', [$note->id], false));
        });
    }
}
