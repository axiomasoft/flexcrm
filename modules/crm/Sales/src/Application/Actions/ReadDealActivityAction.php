<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Application\Actions;

use DateTimeImmutable;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\Access\Contracts\AccessPipeline;
use FlexCrm\Modules\Access\Contracts\FieldPolicyEnforcer;
use FlexCrm\Modules\Sales\Application\Dtos\ReadDealActivityInput;
use FlexCrm\Modules\Sales\Application\Timeline\Ports\TimelineRelatedRecords;
use FlexCrm\Modules\Sales\Application\Timeline\Services\TimelineAccess;
use FlexCrm\Modules\Sales\Domain\Timeline\TimelineCursor;
use FlexCrm\Modules\Sales\Infrastructure\Persistence\Repositories\ReadDealActivityRepository;

final readonly class ReadDealActivityAction
{
    public function __construct(
        private AccessPipeline $access,
        private FieldPolicyEnforcer $fields,
        private TimelineAccess $records,
        private TimelineRelatedRecords $related,
        private ReadDealActivityRepository $repository,
    ) {}

    /**
     * @return array{data: list<array<string, mixed>>, next_cursor: array{id: string, occurred_at: string}|null}
     */
    public function execute(ReadDealActivityInput $input): array
    {
        [$auth, $facts] = $this->records->prepare($input->target, 'view');
        $finance = null;
        $scopes = $this->records->scopes($facts, $finance);
        $authorized = [];

        if ($input->includeRelated !== []) {
            $candidates = $this->access->execute(
                $auth,
                fn ($db): array => $this->related->related($db, $auth->companyId, $input->target, $input->includeRelated),
            );
            foreach ($candidates as $candidate) {
                try {
                    [$relatedAuth, $relatedFacts] = $this->records->prepare($candidate, 'view');
                    $relatedFinance = null;
                    $relatedScopes = $this->records->scopes($relatedFacts, $relatedFinance);
                    $authorized[$candidate->type.':'.$candidate->id] = [$relatedAuth, $relatedFacts, $relatedFinance, $relatedScopes];
                } catch (DomainProblem|WireError $error) {
                    $code = $error instanceof DomainProblem ? ($error->legacyV1Code() ?? $error->errorCode) : $error->errorCode;
                    if (!in_array($code, ['resource_not_found', 'authorization_denied'], true)) {
                        throw $error;
                    }
                }
            }
        }

        $rows = $this->access->execute($auth, function ($db) use ($auth, $facts, $input, $scopes, $finance, $authorized): array {
            $this->records->assertCurrent($input->target, $facts);
            if ($finance !== null) {
                $this->access->execute($finance, static fn () => null);
            }
            $targets = [$input->target];
            $targetScopes = [];
            if ($authorized !== []) {
                foreach ($this->related->related($db, $auth->companyId, $input->target, $input->includeRelated) as $candidate) {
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

            return $this->repository->page(
                $db,
                $auth->companyId,
                $targets,
                $auth->actorId,
                $scopes,
                $input->cursor,
                $targetScopes,
                $input->actionable,
                $input->source,
                $input->limit,
            );
        });

        $more = count($rows) > $input->limit;
        $rows = array_slice($rows, 0, $input->limit);
        $last = $rows[array_key_last($rows)] ?? null;
        $next = $more && $last !== null ? new TimelineCursor($last['id'], new DateTimeImmutable($last['occurred_at'])) : null;

        return [
            'data' => array_map(function (array $row) use ($auth, $authorized): array {
                unset($row['payload'], $row['fileName'], $row['file_name']);
                $isActionable = in_array($row['source_ref_type'] ?? null, ['activity', 'task'], true)
                    || str_starts_with((string) ($row['entry_type'] ?? ''), 'activity.');
                $row = $this->fields->projectRead($auth->fields, $row);
                foreach ($authorized as [$relatedAuth]) {
                    $row = $this->fields->projectRead($relatedAuth->fields, $row);
                }
                $row['actionable'] = $isActionable;

                return $row;
            }, $rows),
            'next_cursor' => $next === null ? null : ['id' => $next->id, 'occurred_at' => $next->timestamp()],
        ];
    }
}
