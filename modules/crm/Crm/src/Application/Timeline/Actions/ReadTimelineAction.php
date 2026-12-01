<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Crm\Application\Timeline\Actions;

use DateTimeImmutable;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\AccessControl\Contracts\AccessPipelinePort;
use FlexCrm\Modules\AccessControl\Contracts\FieldPolicyEnforcerPort;
use FlexCrm\Modules\Crm\Application\Timeline\Ports\TimelineReaderPort;
use FlexCrm\Modules\Crm\Application\Timeline\Ports\TimelineRelatedRecordsPort;
use FlexCrm\Modules\Crm\Application\Timeline\Services\TimelineAccess;
use FlexCrm\Modules\Crm\Contracts\CrmProblem;
use FlexCrm\Modules\Crm\Domain\Timeline\TimelineCursor;
use FlexCrm\Modules\Crm\Domain\Timeline\TimelineTarget;

final readonly class ReadTimelineAction
{
    public function __construct(
        private AccessPipelinePort $access,
        private FieldPolicyEnforcerPort $fields,
        private TimelineAccess $records,
        private TimelineReaderPort $reader,
        private TimelineRelatedRecordsPort $related,
    ) {}

    /** @param list<string> $include
     * @return array{data: list<array<string, mixed>>, next_cursor: array{id: string, occurred_at: string}|null}
     */
    public function execute(TimelineTarget $target, ?TimelineCursor $after, array $include = []): array
    {
        [$auth, $facts] = $this->records->prepare($target, 'view');
        $finance = null;
        $scopes = $this->records->scopes($facts, $finance);
        $authorized = [];
        if ($include !== []) {
            $candidates = $this->access->execute($auth, fn ($db): array => $this->related->related($db, $auth->companyId, $target, $include));
            foreach ($candidates as $candidate) {
                try {
                    [$relatedAuth, $relatedFacts] = $this->records->prepare($candidate, 'view');
                    $relatedFinance = null;
                    $relatedScopes = $this->records->scopes($relatedFacts, $relatedFinance);
                    $authorized[$candidate->type.':'.$candidate->id] = [$relatedAuth, $relatedFacts, $relatedFinance, $relatedScopes];
                } catch (CrmProblem|WireError $error) {
                    if (!in_array($error->errorCode, ['resource_not_found', 'authorization_denied'], true)) {
                        throw $error;
                    }
                }
            }
        }

        $rows = $this->access->execute($auth, function ($db) use ($auth, $facts, $target, $scopes, $finance, $after, $include, $authorized): array {
            $this->records->assertCurrent($target, $facts);
            if ($finance !== null) {
                $this->access->execute($finance, static fn () => null);
            }
            $targets = [$target];
            $targetScopes = [];
            if ($authorized !== []) {
                foreach ($this->related->related($db, $auth->companyId, $target, $include) as $candidate) {
                    $key = $candidate->type.':'.$candidate->id;
                    $proof = $authorized[$key] ?? null;
                    if ($proof !== null) {
                        $this->access->execute($proof[0], fn () => $this->records->assertCurrent($candidate, $proof[1]));
                        if ($proof[2] !== null) {
                            $this->access->execute($proof[2], static fn () => null);
                        }
                        $targets[] = $candidate;
                        $targetScopes[$key] = $proof[3];
                    }
                }
            }

            return $this->reader->page($db, $auth->companyId, $targets, $auth->actorId, $scopes, $after, $targetScopes);
        });
        $more = count($rows) === 51;
        $rows = array_slice($rows, 0, 50);
        $last = $rows[array_key_last($rows)] ?? null;
        $next = $more && $last !== null ? new TimelineCursor($last['id'], new DateTimeImmutable($last['occurred_at'])) : null;

        return [
            'data' => array_map(function (array $row) use ($auth, $authorized): array {
                unset($row['payload']);
                $row = $this->fields->projectRead($auth->fields, $row);
                foreach ($authorized as [$relatedAuth]) {
                    $row = $this->fields->projectRead($relatedAuth->fields, $row);
                }

                return $row;
            }, $rows),
            'next_cursor' => $next === null ? null : ['id' => $next->id, 'occurred_at' => $next->timestamp()],
        ];
    }
}
