<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Provisioning\Contracts;

use FlexChassis\Kernel\Identifiers\UuidV7;

/** A persisted order-line reference. It is neither a payment receipt nor a Wire input. */
final readonly class ReservedAccount
{
    public string $signupKey;

    public function __construct(
        public string $orderId,
        public string $orderLineId,
        public string $ownerIdentityId,
        public string $accountId,
    ) {
        UuidV7::assertValid($orderId, 'orderId');
        UuidV7::assertValid($orderLineId, 'orderLineId');
        UuidV7::assertValid($ownerIdentityId, 'ownerIdentityId');
        UuidV7::assertValid($accountId, 'accountId');
        $this->signupKey = 'checkout:'.$orderLineId;
    }

    public static function isReservedKey(string $key): bool
    {
        return str_starts_with($key, 'checkout:') && UuidV7::isValid(substr($key, 9));
    }

    public function assertMatches(ProvisionAccountCommand $command): void
    {
        if ($command->signupKey !== $this->signupKey || ($command->owner->identity_id ?? null) !== $this->ownerIdentityId
            || $command->entitlements->funding_mode !== 'billium_ar' || $command->isSimResource || $command->scenarioPreset !== null) {
            throw ProvisionAccountCommand::problem('reservation_conflict', 409, 'Provisioning does not match the reserved order line.');
        }
    }
}
