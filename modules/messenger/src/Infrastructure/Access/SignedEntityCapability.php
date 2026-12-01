<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Infrastructure\Access;

use FlexChassis\Runtime\FileSecrets;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexCrm\Modules\Messenger\Application\Ports\EntityDiscussions\EntityCapabilityVerifier;
use FlexCrm\Modules\Messenger\Domain\EntityDiscussions\EntityReference;
use FlexCrm\Modules\Messenger\Domain\MessengerAccess;
use Throwable;

final readonly class SignedEntityCapability implements EntityCapabilityVerifier
{
    public function __construct(private FileSecrets $secrets, private JcsCanonicalizer $canonicalizer) {}

    public function allows(string $token, MessengerAccess $access, EntityReference $entity, int $userEpoch, int $aclVersion): bool
    {
        // v1.<kid>.<base64url RFC 8785 claims>.<hex HMAC-SHA256 of the first three segments>
        if (strlen($token) > 2048 || preg_match('/\Av1\.([A-Za-z0-9_-]{1,64})\.([A-Za-z0-9_-]+)\.([a-f0-9]{64})\z/', $token, $parts) !== 1) {
            return false;
        }
        try {
            ['key' => $key] = $this->secrets->key('entity-cap-hmac.json', 32, $parts[1]);
            if (!hash_equals(hash_hmac('sha256', "v1.{$parts[1]}.{$parts[2]}", $key), $parts[3])) {
                return false;
            }
            $json = base64_decode(strtr($parts[2], '-_', '+/'), true);
            if ($json === false || $this->canonicalizer->canonicalize($json, zeroFloat: true) !== $json) {
                return false;
            }
            $claims = json_decode($json, true, 8, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            return false;
        }

        $now = time();
        $issued = $claims['iat'] ?? null;
        $expires = $claims['exp'] ?? null;

        return is_int($issued) && is_int($expires) && $issued <= $now && $expires > $now && $expires - $issued <= 45
            && ($claims['account_id'] ?? null) === $access->scope->accountId
            && ($claims['incarnation'] ?? null) === $access->scope->incarnation
            && ($claims['company_id'] ?? null) === $access->companyId
            && ($claims['actor_id'] ?? null) === $access->actorId
            && ($claims['active_role_id'] ?? null) === $access->scope->activeRoleId
            && ($claims['entity_type'] ?? null) === $entity->type && ($claims['entity_id'] ?? null) === $entity->id
            && is_int($claims['role_epoch'] ?? null) && $claims['role_epoch'] >= $userEpoch
            && is_int($claims['acl_ver'] ?? null) && $claims['acl_ver'] >= $aclVersion;
    }
}
