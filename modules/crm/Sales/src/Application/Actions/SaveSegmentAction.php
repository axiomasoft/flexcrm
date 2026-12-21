<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Application\Actions;

use FlexCrm\Modules\Sales\Domain\Problems\SalesProblems;
use FlexCrm\Modules\Sales\Infrastructure\Persistence\Repositories\EvaluateSegmentRepository;
use Illuminate\Support\Str;

final readonly class SaveSegmentAction
{
    public function __construct(private EvaluateSegmentRepository $repository) {}

    /**
     * Create a new segment (version 1).
     *
     * @param ?array<string, mixed> $rule
     * @param list<string> $staticContactIds
     * @return array<string, mixed>
     */
    public function create(
        string $name,
        string $mode,
        string $ownerId,
        ?array $rule = null,
        array $staticContactIds = [],
    ): array {
        $trimmed = trim($name);
        if ($trimmed === '' || mb_strlen($trimmed) > 200) {
            throw SalesProblems::invalidInput('Segment name must be between 1 and 200 characters.');
        }
        if (!in_array($mode, ['rules', 'static'], true)) {
            throw SalesProblems::invalidInput('Segment mode must be rules or static.');
        }
        if (!Str::isUuid($ownerId)) {
            throw SalesProblems::invalidInput('Invalid ownerId.');
        }

        if ($mode === 'rules') {
            if ($rule === null || $rule === []) {
                throw SalesProblems::invalidInput('Rule tree is required for rules mode.');
            }
            $this->repository->validateRuleTree($rule);
            $staticContactIds = [];
        } else {
            $rule = null;
            if (count($staticContactIds) > EvaluateSegmentRepository::MAX_STATIC_CONTACTS) {
                throw SalesProblems::invalidInput('Static segment cannot exceed 500 contacts.');
            }
        }

        return $this->repository->createSegment($trimmed, $mode, $ownerId, $rule, $staticContactIds);
    }

    /**
     * Update an existing segment by creating a new immutable rule_version.
     *
     * @param ?array<string, mixed> $rule
     * @param ?list<string> $staticContactIds
     * @return array<string, mixed>
     */
    public function update(
        string $segmentId,
        int $expectedVersion,
        string $actorId,
        ?string $name = null,
        ?array $rule = null,
        ?array $staticContactIds = null,
    ): array {
        if (!Str::isUuid($segmentId) || $expectedVersion < 1) {
            throw SalesProblems::invalidInput('Valid segmentId and expectedVersion >= 1 are required.');
        }
        if ($name !== null && (trim($name) === '' || mb_strlen(trim($name)) > 200)) {
            throw SalesProblems::invalidInput('Segment name must be between 1 and 200 characters.');
        }
        if ($rule !== null) {
            $this->repository->validateRuleTree($rule);
        }
        if ($staticContactIds !== null && count($staticContactIds) > EvaluateSegmentRepository::MAX_STATIC_CONTACTS) {
            throw SalesProblems::invalidInput('Static segment cannot exceed 500 contacts.');
        }

        return $this->repository->updateSegment($segmentId, $expectedVersion, $actorId, $name, $rule, $staticContactIds);
    }
}
