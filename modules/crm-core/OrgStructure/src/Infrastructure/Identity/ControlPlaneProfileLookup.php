<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OrgStructure\Infrastructure\Identity;

use FlexChassis\Wire\Client\WireClient;
use FlexChassis\Wire\Signing\WireContext;
use FlexChassis\Wire\Signing\WireHeaderConfig;
use FlexChassis\Wire\WireOperation;
use FlexChassis\Wire\WireOutcome;
use FlexCrm\Modules\OrgStructure\Application\Ports\OrgTransactionPort;
use FlexCrm\Modules\OrgStructure\Application\Ports\ProfileLookupPort;
use FlexCrm\Modules\OrgStructure\Application\Ports\UuidGeneratorPort;
use FlexCrm\Modules\OrgStructure\Contracts\Exceptions\OrgValidationException;
use FlexCrm\Modules\OrgStructure\Infrastructure\Persistence\PgConnectionResolver;

final readonly class ControlPlaneProfileLookup implements ProfileLookupPort
{
    private const string GLOBAL_EVENT_ACCOUNT = '00000000-0000-7000-8000-000000000000';

    public function __construct(
        private OrgTransactionPort $tx,
        private PgConnectionResolver $connections,
        private UuidGeneratorPort $uuids,
        private WireClient $wire,
        private WireHeaderConfig $headers,
    ) {}

    public function fetchProfile(string $identityId, int $minimumVersion, string $eventAccountId): array
    {
        $this->wire->refuseInsideTransaction();
        $claims = $this->tx->run(function () use ($eventAccountId): array {
            $scope = $this->tx->scope();
            if ($eventAccountId !== self::GLOBAL_EVENT_ACCOUNT && $eventAccountId !== $scope->accountId) {
                throw new OrgValidationException('The profile event does not match the active tenant account.');
            }

            $epochs = $this->connections->connection()->selectOne(
                <<<'SQL'
                SELECT ent.policy_epoch, tree.hierarchy_epoch
                  FROM org.org_entitlement_cache ent
                  CROSS JOIN org.org_tree_meta tree
                 WHERE ent.id = 1 AND ent.account_id = ? AND tree.id = 1
                SQL,
                [$scope->accountId],
                false,
            );
            if ($epochs === null) {
                throw new OrgValidationException('Tenant epochs are unavailable for the profile lookup.');
            }

            return [
                'account_id' => $scope->accountId,
                'incarnation' => $scope->incarnation,
                'company_id' => $scope->scopeId,
                'company_mode' => $scope->scopeMode->value,
                'actor_id' => $scope->actorId,
                'active_role_id' => $scope->activeRoleId,
                'active_role_slug' => $scope->activeRoleSlug,
                'role_revision' => 0,
                'policy_epoch' => (int) $epochs->policy_epoch,
                'access_epoch' => 0,
                'org_epoch' => (int) $epochs->hierarchy_epoch,
                'issuer_cell' => 'crm-core',
                'audience_cell' => 'control-plane',
                'issued_at_unix_ms' => (int) floor(microtime(true) * 1000),
                'nonce' => bin2hex(random_bytes(16)),
                'hop_count' => 0,
            ];
        });

        $receipt = $this->wire->call(
            new WireOperation('cp.identity.fetch_profile', 'POST', '/internal/v1/identity/fetch-profile', false, accountLevel: true),
            WireContext::fromClaims($claims, $this->headers, accountLevel: true),
            $this->uuids->nextUuidV7(),
            null,
            json_encode([
                'account_id' => $claims['account_id'],
                'identity_id' => $identityId,
                'min_profile_version' => $minimumVersion,
            ], JSON_THROW_ON_ERROR),
        );
        $profile = $receipt->result->data;
        if ($receipt->result->outcome !== WireOutcome::Applied || $profile === null
            || ($profile->identity_id ?? null) !== $identityId
            || !is_int($version = $profile->profile_version ?? null) || $version < $minimumVersion
            || !is_string($profile->email ?? null) || !is_string($profile->full_name ?? null)
            || !is_string($profile->locale ?? null) || !is_string($profile->timezone ?? null)
            || !property_exists($profile, 'phone') || ($profile->phone !== null && !is_string($profile->phone))) {
            throw new OrgValidationException('The control plane did not return the requested identity profile.');
        }

        return [
            'version' => $version,
            'attributes' => [
                'email' => $profile->email,
                'full_name' => $profile->full_name,
                'phone' => $profile->phone,
                'locale' => $profile->locale,
                'timezone' => $profile->timezone,
            ],
        ];
    }
}
