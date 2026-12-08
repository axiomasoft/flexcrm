<?php

declare(strict_types=1);

namespace App\Operations;

use FlexChassis\Kernel\Json\JcsDigest;
use FlexChassis\Runtime\Operations\OperationPipeline;
use FlexChassis\Runtime\Operations\OperationResultEnvelope;
use Illuminate\Database\ConnectionInterface;
use LogicException;

final class OperationReceiptStore
{
    public function fence(ConnectionInterface $db, string $operation, string $key, string $digest, string $principal): ?OperationResultEnvelope
    {
        $row = $db->selectOne("SELECT * FROM integration.fence_operation_v1(?, ?, decode(?, 'hex'), ?::uuid)",
            [$operation, $key, substr($digest, strlen(JcsDigest::PREFIX)), $principal], false);

        return match ($row?->outcome) {
            'fresh' => null,
            'busy' => throw OperationPipeline::commandInProgress(),
            'mismatch' => throw OperationPipeline::idempotencyPayloadMismatch(),
            'replay' => new OperationResultEnvelope((int) $row->status, json_decode($row->body, true, flags: JSON_THROW_ON_ERROR), replayed: true),
            default => throw new LogicException('Invalid operation receipt returned by the journal.'),
        };
    }

    public function store(ConnectionInterface $db, string $operation, string $key, string $digest, string $principal, OperationResultEnvelope $result): void
    {
        $db->selectOne("SELECT integration.store_operation_v1(?, ?, decode(?, 'hex'), ?::uuid, ?::smallint, ?::jsonb)",
            [$operation, $key, substr($digest, strlen(JcsDigest::PREFIX)), $principal, $result->httpStatus,
                json_encode($result->payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)], false);
    }
}
