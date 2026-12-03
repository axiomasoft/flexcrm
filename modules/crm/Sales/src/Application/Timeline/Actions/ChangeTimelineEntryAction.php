<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Application\Timeline\Actions;

use FlexCrm\Modules\Access\Contracts\AccessPipelinePort;
use FlexCrm\Modules\Sales\Application\Stage\Services\SalesCommandReplay;
use FlexCrm\Modules\Sales\Application\Timeline\Services\TimelineAccess;
use FlexCrm\Modules\Sales\Contracts\TimelineWriterPort;
use FlexCrm\Modules\Sales\Domain\Timeline\TimelineTarget;

final readonly class ChangeTimelineEntryAction
{
    public function __construct(
        private AccessPipelinePort $access,
        private TimelineAccess $records,
        private TimelineWriterPort $writer,
        private SalesCommandReplay $replay,
    ) {}

    public function execute(TimelineTarget $target, string $id, string $text, bool $hide, array $command): void
    {
        [$auth, $facts] = $this->records->prepare($target, 'edit', input: [($hide ? 'hide_reason' : 'body') => $text]);
        $finance = null;
        $scopes = $this->records->scopes($facts, $finance);
        $this->access->execute($auth, function ($db) use ($auth, $facts, $target, $id, $scopes, $finance, $text, $hide, $command): void {
            $this->records->assertCurrent($target, $facts);
            if ($finance !== null) {
                $this->access->execute($finance, static fn () => null);
            }
            $this->replay->execute($auth->companyId, 'timeline:change:'.$auth->actorId, $command, function () use ($db, $auth, $target, $id, $scopes, $text, $hide): array {
                if ($hide) {
                    $this->writer->hide($db, $auth->companyId, $target, $id, $auth->actorId, $scopes, $text);
                } else {
                    $this->writer->editNote($db, $auth->companyId, $target, $id, $auth->actorId, $scopes, $text);
                }

                return ['id' => $id];
            });
        });
    }
}
