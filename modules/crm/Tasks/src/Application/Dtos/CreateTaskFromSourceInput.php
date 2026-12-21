<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Dtos;

use FlexCrm\Modules\Tasks\Application\Task\Services\TaskInputMapper;
use FlexCrm\Modules\Tasks\Domain\Task\TaskRuleViolation;
use Ramsey\Uuid\Uuid;

final readonly class CreateTaskFromSourceInput
{
    /** @param array{kind:string,space:string,channelId:string,messageId:string} $source */
    public function __construct(
        public array $source,
        public string $title,
        public string $assigneeId,
        public bool $requiresAcceptance,
        public ?string $projectId = null,
        public ?string $dueAt = null,
        array $providedFields = [],
    ) {
        if (array_diff($providedFields, ['source', 'title', 'assigneeId', 'requiresAcceptance', 'projectId', 'dueAt'])
            || !self::validReference($source) || !self::uuid($assigneeId) || ($projectId !== null && !self::uuid($projectId))
            || trim($title) === '' || mb_strlen($title) > 255 || preg_match('/[\x00-\x1f\x7f]/', $title)) {
            throw TaskRuleViolation::invalidInput('Invalid task or message reference.');
        }
        if ($dueAt !== null && (!preg_match('/\A\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d(?:\.\d{1,6})?(?:Z|[+-]\d\d:\d\d)\z/', $dueAt)
            || date_parse($dueAt)['warning_count'] || date_parse($dueAt)['error_count'])) {
            throw TaskRuleViolation::invalidInput('Invalid task deadline.');
        }
    }

    public static function validReference(array $source): bool
    {
        $kind = $source['kind'] ?? null;
        if ($kind === 'message') {
            return count($source) === 4
                && in_array($source['space'] ?? null, ['messenger', 'entity_discussions'], true)
                && self::uuid($source['channelId'] ?? null)
                && self::uuid($source['messageId'] ?? null);
        }
        if ($kind === 'canvas') {
            $allowed = ['kind', 'nodeId', 'objectId', 'revisionId'];
            if (array_diff(array_keys($source), $allowed) !== []) {
                return false;
            }
            if (!self::uuid($source['nodeId'] ?? null) || !self::uuid($source['objectId'] ?? null)) {
                return false;
            }
            if (array_key_exists('revisionId', $source) && !self::uuid($source['revisionId'])) {
                return false;
            }

            return true;
        }

        return false;
    }

    private static function uuid(mixed $id): bool
    {
        return is_string($id) && strlen($id) === 36 && strtolower($id) === $id && Uuid::isValid($id);
    }

    public function fields(): array
    {
        return TaskInputMapper::fields(new CreateTaskInput(
            title: trim($this->title), assigneeId: $this->assigneeId, projectId: $this->projectId,
            requiresAcceptance: $this->requiresAcceptance, dueAt: $this->dueAt,
        ));
    }
}
