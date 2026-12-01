<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Erasure;

use Ramsey\Uuid\Uuid;

final readonly class ErasureCellReceipt
{
    public function __construct(public string $operationId, public string $status, public array $holds = [])
    {
        if (!Uuid::isValid($operationId) || !in_array($status, ['accepted', 'completed', 'legally_held'], true)
            || ($status === 'legally_held') !== ($holds !== []) || !array_is_list($holds)) {
            throw new \UnexpectedValueException('Invalid erasure cell receipt.');
        }
        foreach ($holds as $hold) {
            if (!is_array($hold) || count($hold) !== 4
                || !is_string($hold['node_id'] ?? null) || !Uuid::isValid($hold['node_id'])
                || !is_string($hold['hold_id'] ?? null) || !Uuid::isValid($hold['hold_id'])
                || !is_string($hold['retain_until'] ?? null) || strtotime($hold['retain_until']) === false
                || ($hold['legal_basis'] ?? null) !== '402-ФЗ Art. 29') {
                throw new \UnexpectedValueException('Invalid statutory hold receipt.');
            }
        }
    }

    public function terminal(): bool
    {
        return $this->status !== 'accepted';
    }

    public function toArray(): array
    {
        return ['operation_id' => $this->operationId, 'status' => $this->status, 'holds' => $this->holds];
    }
}
