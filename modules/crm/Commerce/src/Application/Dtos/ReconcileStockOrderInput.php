<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Commerce\Application\Dtos;

use FlexChassis\Kernel\Money\ZeroFloatAssertion;
use FlexCrm\Modules\Commerce\Domain\Problems\CommerceProblems;
use InvalidArgumentException;

final readonly class ReconcileStockOrderInput
{
    public const array ALLOWED_ACTIONS = [
        'reconcile',
        'reserve',
        'fulfill',
        'ship',
        'release_remaining',
    ];

    /**
     * @param list<array{
     *     orderLineRef: string,
     *     itemId: string,
     *     quantity: int,
     *     isService?: bool,
     *     fulfillmentId?: ?string,
     *     expiresAt?: ?string,
     *     plannedFulfillmentAt?: ?string
     * }> $lines
     */
    public function __construct(
        public string $orderId,
        public string $warehouseId,
        public string $action,
        public array $lines,
        public int $expectedVersion,
        public ?string $idempotencyKey = null,
        public ?string $fulfillmentId = null,
        public ?string $trackingNumber = null,
        public ?string $carrier = null,
        public ?string $reason = null,
    ) {}

    public static function fromArray(string $orderId, array $input, ?string $idempotencyKey = null): self
    {
        try {
            ZeroFloatAssertion::assertNoFloatsRecursive($input);
        } catch (InvalidArgumentException) {
            throw CommerceProblems::invalid();
        }

        $action = (string) ($input['action'] ?? 'reconcile');
        if (! in_array($action, self::ALLOWED_ACTIONS, true)) {
            throw CommerceProblems::invalid();
        }

        $warehouseId = (string) ($input['warehouseId'] ?? '');
        if ($orderId === '' || $warehouseId === '') {
            throw CommerceProblems::invalid();
        }

        $expectedVersion = $input['expectedVersion'] ?? 1;
        if (! is_int($expectedVersion) || $expectedVersion < 1) {
            throw CommerceProblems::invalid();
        }

        $rawLines = $input['lines'] ?? [];
        if (! is_array($rawLines)) {
            throw CommerceProblems::invalid();
        }

        $lines = [];
        foreach ($rawLines as $line) {
            if (! is_array($line)) {
                throw CommerceProblems::invalid();
            }
            $qty = $line['quantity'] ?? 0;
            if (! is_int($qty) || $qty < 0) {
                throw CommerceProblems::invalid();
            }
            $lines[] = [
                'orderLineRef' => (string) ($line['orderLineRef'] ?? ''),
                'itemId' => (string) ($line['itemId'] ?? ''),
                'quantity' => $qty,
                'isService' => (bool) ($line['isService'] ?? false),
                'fulfillmentId' => isset($line['fulfillmentId']) ? (string) $line['fulfillmentId'] : null,
                'expiresAt' => isset($line['expiresAt']) ? (string) $line['expiresAt'] : null,
                'plannedFulfillmentAt' => isset($line['plannedFulfillmentAt']) ? (string) $line['plannedFulfillmentAt'] : null,
            ];
        }

        return new self(
            orderId: $orderId,
            warehouseId: $warehouseId,
            action: $action,
            lines: $lines,
            expectedVersion: $expectedVersion,
            idempotencyKey: $idempotencyKey ?? (isset($input['idempotencyKey']) ? (string) $input['idempotencyKey'] : null),
            fulfillmentId: isset($input['fulfillmentId']) ? (string) $input['fulfillmentId'] : null,
            trackingNumber: isset($input['trackingNumber']) ? (string) $input['trackingNumber'] : null,
            carrier: isset($input['carrier']) ? (string) $input['carrier'] : null,
            reason: isset($input['reason']) ? (string) $input['reason'] : null,
        );
    }
}
