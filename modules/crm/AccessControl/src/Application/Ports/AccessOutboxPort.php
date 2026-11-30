<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AccessControl\Application\Ports;

use FlexCrm\Modules\AccessControl\Contracts\PreparedAuthorization;

interface AccessOutboxPort
{
    /**
     * @param array<string, mixed> $payload
     * @param list<string> $consumers
     */
    public function publishRoleChange(
        object $db,
        PreparedAuthorization $auth,
        string $operationId,
        string $traceparent,
        array $payload,
        string $eventType,
        array $consumers,
    ): void;

    /**
     * @param array<string, mixed> $payload
     * @param list<string> $consumers
     */
    public function publishRoleSwitch(
        object $db,
        string $eventId,
        string $accountId,
        string $companyId,
        string $actorId,
        string $roleId,
        int $sequence,
        int $sessionEpoch,
        string $traceparent,
        array $payload,
        array $consumers,
    ): void;
}
