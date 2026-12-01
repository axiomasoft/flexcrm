<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Crm\Application\Timeline\Services;

use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\AccessControl\Contracts\AccessPipelinePort;
use FlexCrm\Modules\AccessControl\Contracts\PreparedAuthorization;
use FlexCrm\Modules\Crm\Application\Company\Services\CrmRecordAccess;
use FlexCrm\Modules\Crm\Application\Stage\Ports\SalesRecordRepository;
use FlexCrm\Modules\Crm\Application\Stage\Services\StageTransitioner;
use FlexCrm\Modules\Crm\Contracts\CrmProblem;
use FlexCrm\Modules\Crm\Contracts\CrmRecordRepository;
use FlexCrm\Modules\Crm\Contracts\RecordType;
use FlexCrm\Modules\Crm\Domain\Stage\SalesEntity;
use FlexCrm\Modules\Crm\Domain\Timeline\TimelineTarget;
use FlexCrm\Modules\Crm\Domain\Timeline\TimelineVisibility;

final readonly class TimelineAccess
{
    public const array FIELDS = [
        'id', 'occurred_at', 'entry_type', 'visibility_scope', 'author_id', 'title', 'body', 'is_editable', 'edited_at',
    ];

    public function __construct(
        private AccessPipelinePort $access,
        private ScopedDatabasePort $database,
        private CrmRecordRepository $records,
        private SalesRecordRepository $sales,
    ) {}

    /** @return array{PreparedAuthorization, array<string, mixed>} */
    public function prepare(TimelineTarget $target, string $action, array $fields = self::FIELDS, ?array $input = null): array
    {
        $facts = $this->database->run(fn (): array => $this->facts($target));
        $auth = $this->access->prepare('crm.'.$target->type.'.'.$action, $fields, input: $input, resource: $facts);
        if ($auth->companyId !== $facts['company_id']) {
            throw CrmRecordAccess::missing();
        }

        return [$auth, $facts];
    }

    /** @param array<string, mixed> $facts @return list<TimelineVisibility> */
    public function scopes(array $facts, ?PreparedAuthorization &$finance = null): array
    {
        $finance = null;
        try {
            $finance = $this->access->prepare('crm.timeline.view_finance', [], resource: $facts);
        } catch (WireError|CrmProblem $error) {
            if ($error->errorCode !== 'authorization_denied') {
                throw $error;
            }
        }

        return TimelineVisibility::allowed($finance !== null);
    }

    /** @param array<string, mixed> $expected */
    public function assertCurrent(TimelineTarget $target, array $expected): void
    {
        if ($this->facts($target) !== $expected) {
            throw new CrmProblem('authorization_changed', 409, 'The timeline record changed during authorization.', true);
        }
    }

    /** @return array<string, mixed> */
    private function facts(TimelineTarget $target): array
    {
        $base = RecordType::tryFrom($target->type);
        if ($base !== null) {
            $row = $this->records->find($base, $target->id) ?? throw CrmRecordAccess::missing();

            return CrmRecordAccess::resource($row);
        }

        $row = $this->sales->findVisible(SalesEntity::from($target->type), $target->id);

        return StageTransitioner::facts($row);
    }
}
