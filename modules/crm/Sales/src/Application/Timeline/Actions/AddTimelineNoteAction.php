<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Application\Timeline\Actions;

use DateTimeImmutable;
use FlexCrm\Modules\Access\Contracts\AccessPipeline;
use FlexCrm\Modules\Sales\Application\Stage\Services\SalesCommandReplay;
use FlexCrm\Modules\Sales\Application\Timeline\Services\TimelineAccess;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Sales\Domain\Problems\SalesProblems;
use FlexCrm\Modules\Sales\Contracts\TimelineEntryDto;
use FlexCrm\Modules\Sales\Contracts\TimelineWriter;
use FlexCrm\Modules\Sales\Domain\Timeline\TimelineTarget;
use FlexCrm\Modules\Sales\Domain\Timeline\TimelineVisibility;

final readonly class AddTimelineNoteAction
{
    public function __construct(
        private AccessPipeline $access,
        private TimelineAccess $records,
        private TimelineWriter $writer,
        private SalesCommandReplay $replay,
    ) {}

    /** @return array{id: string, occurred_at: string} */
    public function execute(TimelineTarget $target, TimelineVisibility $visibility, string $body, array $command): array
    {
        [$auth, $facts] = $this->records->prepare($target, 'edit', input: ['body' => $body, 'visibility_scope' => $visibility->value]);
        $finance = null;
        if ($visibility === TimelineVisibility::Finance && !in_array($visibility, $this->records->scopes($facts, $finance), true)) {
            throw SalesProblems::fromCode('authorization_denied', 403, 'Finance timeline visibility is unavailable.');
        }

        return $this->access->execute($auth, function ($db) use ($auth, $facts, $target, $visibility, $body, $finance, $command): array {
            $this->records->assertCurrent($target, $facts);
            if ($finance !== null) {
                $this->access->execute($finance, static fn () => null);
            }

            return $this->replay->execute($auth->companyId, 'timeline:add:'.$auth->actorId, $command, function () use ($db, $auth, $target, $visibility, $body): array {
                $entry = $this->writer->append($db, new TimelineEntryDto(
                    $auth->companyId, new DateTimeImmutable(), 'note', $visibility, 'crm', [$target], $auth->actorId, body: $body,
                ));

                return ['id' => $entry->id, 'occurred_at' => $entry->timestamp()];
            });
        });
    }
}
