<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Dtos;

use FlexCrm\Modules\Tasks\Domain\Task\TaskRuleViolation;
use FlexCrm\Modules\Tasks\Domain\Task\TaskTransition;
use Ramsey\Uuid\Uuid;

final readonly class RecordTaskResultInput
{
    /** @param array{text?:string,url?:string,files?:list<array{nodeId:string,revisionId:string}>}|null $result */
    public function __construct(
        public string $id,
        public ?int $version = null,
        public ?string $rejectReason = null,
        public ?array $result = null,
        public ?int $attemptNo = null,
        public ?bool $confirmCancelPending = null,
        array $providedFields = [],
        public ?string $legacyReason = null,
    ) {
        if (array_diff($providedFields, ['version', 'rejectReason', 'result', 'attemptNo', 'confirmCancelPending'])
            || !Uuid::isValid($id) || strlen($id) !== 36
            || ($version !== null && ($version < 1 || $version > 9007199254740991))
            || ($attemptNo !== null && ($attemptNo < 1 || $attemptNo > 2147483647))
            || ($result !== null && !self::validResult($result))) {
            throw self::invalid();
        }
        foreach (['result', 'attemptNo', 'confirmCancelPending'] as $name) {
            if (in_array($name, $providedFields, true) && $this->$name === null) {
                throw self::invalid();
            }
        }
    }

    public function validate(TaskTransition $transition, ?string $key): void
    {
        $extended = $this->result !== null || $this->attemptNo !== null || $this->confirmCancelPending !== null;
        if ($extended && ($this->version === null || $key === null || $key === '')) {
            throw self::invalid();
        }
        if ($transition === TaskTransition::Reject) {
            if ($this->legacyReason !== null || !self::nonBlank($this->rejectReason, 4096) || mb_strlen($this->rejectReason) > 2000) {
                throw self::invalid();
            }
        } elseif ($this->rejectReason !== null) {
            throw self::invalid();
        }

        $valid = match ($transition) {
            TaskTransition::Submit => $this->attemptNo === null && $this->confirmCancelPending === null,
            TaskTransition::Accept, TaskTransition::Reject => $this->result === null && $this->confirmCancelPending === null,
            TaskTransition::Cancel => $this->result === null && (!$extended || ($this->attemptNo !== null && $this->confirmCancelPending === true)),
            default => !$extended,
        };
        if (!$valid) {
            throw self::invalid();
        }
    }

    private static function validResult(array $result): bool
    {
        if (count($result) !== 1) {
            return false;
        }
        if (array_key_exists('files', $result)) {
            return AttachResultRevisionInput::valid($result['files']);
        }
        if (isset($result['text'])) {
            return self::nonBlank($result['text'], 16384);
        }

        $url = $result['url'] ?? null;
        if (!is_string($url) || strlen($url) > 2048 || !str_starts_with($url, 'https://')
            || str_contains($url, '\\') || preg_match('/[\s\p{Cc}]/u', $url) !== 0
            || filter_var($url, FILTER_VALIDATE_URL) === false) {
            return false;
        }
        $parts = parse_url($url);

        return isset($parts['host']) && !isset($parts['user']) && !isset($parts['pass']) && ($parts['port'] ?? 443) > 0;
    }

    private static function nonBlank(mixed $value, int $maxBytes): bool
    {
        return is_string($value) && strlen($value) <= $maxBytes && !str_contains($value, "\0") && preg_match('/\S/u', $value) === 1;
    }

    private static function invalid(): TaskRuleViolation
    {
        return TaskRuleViolation::invalidInput('Invalid task result or review command.', 'validation_failed');
    }
}
