<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Tests\Integration;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexCrm\Modules\Sales\Domain\Activity\ActivityInput;
use FlexCrm\Modules\Sales\Domain\Timeline\TimelineTarget;
use FlexCrm\Modules\Sales\Infrastructure\Persistence\Repositories\PgActivityRepository;
use Illuminate\Database\PostgresConnection;
use PDO;

require_once __DIR__.'/CrmTimelinePostgresTestCase.php';

final class EmailActivityQ29DedupeTest extends CrmTimelinePostgresTestCase
{
    public function testConcurrentEmailCreatesExactlyOneActivity(): void
    {
        $messageId = UuidV7::generate().'@example.test';
        $activity = new ActivityInput('email', 'done', 'in', 'Email',
            [new TimelineTarget('deal', UuidV7::generate())], emailMeta: ['message_id' => $messageId]);
        try {
            $results = $this->parallel(2, function (PDO $pdo) use ($activity): string {
                $db = new PostgresConnection($pdo);

                return $db->transaction(function () use ($db, $pdo, $activity): string {
                    $this->scope($pdo, $this->companyA);
                    $result = (new PgActivityRepository())->create($db, $this->companyA, $this->actor, null, $activity);

                    return ($result['created'] ? 'created:' : 'replayed:').$result['id'];
                });
            });
            sort($results);
            self::assertStringStartsWith('created:', $results[0]);
            self::assertSame('replayed:'.substr($results[0], strlen('created:')), $results[1]);
            $this->transaction(function (PostgresConnection $db) use ($messageId): void {
                self::assertSame(1, (int) $db->scalar(
                    "SELECT count(*) FROM crm.crm_activities WHERE company_id = ? AND email_meta->>'message_id' = ?",
                    [$this->companyA, $messageId], false,
                ));
            });
        } finally {
            $db = new PostgresConnection(self::runtime());
            $db->transaction(function () use ($db): void {
                $this->scope($db->getPdo(), $this->companyA);
                $db->delete('DELETE FROM crm.crm_activities WHERE company_id = ?', [$this->companyA]);
            });
        }
    }

    public function testArchiveReleasesEmailKeyAndCallMetadataDoesNotParticipate(): void
    {
        $this->transaction(function (PostgresConnection $db): void {
            $activities = new PgActivityRepository();
            $meta = ['message_id' => UuidV7::generate().'@example.test'];
            $targets = [new TimelineTarget('deal', UuidV7::generate())];
            $email = new ActivityInput('email', 'done', 'in', 'Email', $targets, emailMeta: $meta);
            $original = $activities->create($db, $this->companyA, $this->actor, null, $email);
            $db->update('UPDATE crm.crm_activities SET archived_at = clock_timestamp() WHERE id = ?', [$original['id']]);
            self::assertTrue($activities->create($db, $this->companyA, $this->actor, null, $email)['created']);
            $call = new ActivityInput('call', 'done', 'in', 'Call', $targets, emailMeta: $meta);
            self::assertTrue($activities->create($db, $this->companyA, $this->actor, null, $call)['created']);
        });
    }
}
