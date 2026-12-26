<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Domain\Events;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Outbound Standard Webhooks 1.0 payload `flexcrm.sibling.session_revoked.v1` (`domains/08` §3.2)
 * delivered immediately via `Proxyma` (`aifina_mtls_sibling`) when an `app:accounting` seat is revoked,
 * an employee is deactivated, or an active role assignment changes.
 */
final readonly class ExternalSessionRevokedV1
{
    public const string EVENT_TYPE = 'flexcrm.sibling.session_revoked.v1';
    public const string SCHEMA_VERSION = '1.0';

    public function __construct(
        public string $eventId,
        public string $accountId,
        public string $actorUserId,
        public string $appSlug,
        public string $installedAppId,
        public string $reasonCode,
        public int $minValidAppSeatEpoch,
        public int $minValidRoleEpoch,
        public int $revEpoch,
        public int $policyEpoch,
        public DateTimeImmutable $occurredAt,
        public ?int $appGrantEpoch = null,
        public ?string $companyId = null,
        public ?string $activeRoleId = null,
        public ?int $mappingVersion = null,
        public ?int $assignmentEpoch = null,
        public ?string $seatAllocationId = null,
        public ?int $seatEpoch = null,
        public ?int $aifinaPolicyEpoch = null,
    ) {}

    /**
     * @return array<string, int|string>
     */
    #[\NoDiscard]
    public function toWebhookPayload(): array
    {
        $payload = [
            'event_id' => $this->eventId,
            'event_type' => self::EVENT_TYPE,
            'schema_version' => self::SCHEMA_VERSION,
            'account_id' => $this->accountId,
            'actor_user_id' => $this->actorUserId,
            'app_slug' => $this->appSlug,
            'installed_app_id' => $this->installedAppId,
            'reason_code' => $this->reasonCode,
            'min_valid_app_seat_epoch' => $this->minValidAppSeatEpoch,
            'min_valid_role_epoch' => $this->minValidRoleEpoch,
            'rev_epoch' => $this->revEpoch,
            'policy_epoch' => $this->policyEpoch,
            'occurred_at' => $this->occurredAt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'),
        ];

        $optional = [
            'app_grant_epoch' => $this->appGrantEpoch,
            'company_id' => $this->companyId,
            'active_role_id' => $this->activeRoleId,
            'mapping_version' => $this->mappingVersion,
            'assignment_epoch' => $this->assignmentEpoch,
            'seat_allocation_id' => $this->seatAllocationId,
            'seat_epoch' => $this->seatEpoch,
            'aifina_policy_epoch' => $this->aifinaPolicyEpoch,
        ];

        foreach ($optional as $key => $value) {
            if ($value !== null) {
                $payload[$key] = $value;
            }
        }

        return $payload;
    }
}
