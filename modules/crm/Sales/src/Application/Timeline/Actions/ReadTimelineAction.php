<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Application\Timeline\Actions;

use DateTimeImmutable;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\Access\Contracts\AccessPipeline;
use FlexCrm\Modules\Access\Contracts\FieldPolicyEnforcer;
use FlexCrm\Modules\Sales\Application\Timeline\Ports\TimelineReader;
use FlexCrm\Modules\Sales\Application\Timeline\Ports\TimelineRelatedRecords;
use FlexCrm\Modules\Sales\Application\Timeline\Services\TimelineAccess;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Sales\Domain\Timeline\TimelineCursor;
use FlexCrm\Modules\Sales\Domain\Timeline\TimelineTarget;

final readonly class ReadTimelineAction
{
    public function __construct(
        private AccessPipeline $access,
        private FieldPolicyEnforcer $fields,
        private TimelineAccess $records,
        private TimelineReader $reader,
        private TimelineRelatedRecords $related,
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
                } catch (DomainProblem|WireError $error) {
                    if (!in_array($error instanceof DomainProblem ? ($error->legacyV1Code() ?? $error->errorCode) : $error->errorCode, ['resource_not_found', 'authorization_denied'], true)) {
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
