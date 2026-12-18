<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Dtos;

final readonly class TransitionTaskInput
{
    public function __construct(
        public string $id,
        public ?int $version = null,
        public ?string $rejectReason = null,
        public ?array $result = null,
        public ?int $attemptNo = null,
        public ?bool $confirmCancelPending = null,
        private array $providedFields = [],
    ) {}

    public function resultInput(): RecordTaskResultInput
    {
        $fields = array_map(static fn (string $field): string => match ($field) {
            'reject_reason' => 'rejectReason', 'attempt_no' => 'attemptNo', 'confirm_cancel_pending' => 'confirmCancelPending',
            default => $field,
        }, $this->providedFields);
        return new RecordTaskResultInput($this->id, $this->version, $this->rejectReason, $this->result,
            $this->attemptNo, $this->confirmCancelPending, $fields);
    }
}
