<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Application\Services;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Organization\Application\Ports\IdentityWireGateway;
use FlexCrm\Modules\Organization\Application\Ports\OrgCache;
use FlexCrm\Modules\Organization\Contracts\UuidGenerator;
use FlexCrm\Modules\Organization\Domain\OrgIdentifier;
use FlexCrm\Modules\Organization\Domain\Problems\OrganizationProblems;

final readonly class TokenManagementService
{
    public function __construct(
        private IdentityWireGateway $gateway,
        private UuidGenerator $uuids,
        private OrgCache $cache,
    ) {}

    /**
     * @param  array<string, mixed>  $claims
     * @param  array{string, string, bool}|null  $cursor
     * @return list<array<string, mixed>>
     */
    public function list(array $claims, ?array $cursor, int $limit): array
    {
        $reply = $this->gateway->invoke('cp.identity.list_tokens', $claims, $this->uuids->nextUuidV7(), []);
        if (!is_array($reply['tokens'] ?? null)) {
            throw self::invalidReceipt();
        }
        $tokens = [];
        $reverse = $cursor[2] ?? false;
        foreach ($reply['tokens'] as $token) {
            if (!is_array($token) || !is_string($token['expires_at'] ?? null) || strtotime($token['expires_at']) <= time()
                || ($token['revoked_at'] ?? null) !== null) {
                continue;
            }
            $metadata = self::metadata($token);
            if ($cursor === null || ($reverse ? $metadata['id'] < $cursor[1] : $metadata['id'] > $cursor[1])) {
                $tokens[] = $metadata;
            }
        }
        usort($tokens, static fn (array $left, array $right): int => $reverse
            ? strcmp($right['id'], $left['id']) : strcmp($left['id'], $right['id']));

        return array_slice($tokens, 0, $limit + 1);
    }

    /**
     * @param  list<mixed>  $abilities
     * @param  list<string>  $permissions
     */
    public static function assertAbilities(array $abilities, array $permissions): void
    {
        if (!array_is_list($abilities) || $abilities === [] || count($abilities) > 64) {
            throw OrganizationProblems::fromCode('validation_failed', 422);
        }
        foreach ($abilities as $ability) {
            if (!is_string($ability) || preg_match('/\A[a-z][a-z0-9_-]*(?:[.:][a-z0-9_-]+)*\z/', $ability) !== 1
                || strlen($ability) > 128) {
                throw OrganizationProblems::fromCode('validation_failed', 422);
            }
            if (!in_array($ability, $permissions, true)) {
                throw OrganizationProblems::fromCode('ability_required', 403);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $claims
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function issue(array $claims, string $operationId, array $input): array
    {
        $result = $this->gateway->invoke('cp.identity.issue_token', $claims, $operationId, [
            'company_id' => $claims['company_id'],
            'active_role_id' => $claims['active_role_id'],
            'name' => $input['name'],
            'abilities' => $input['abilities'],
            'ttl_seconds' => $input['ttl_seconds'],
        ], $operationId);
        if (($result['company_id'] ?? null) !== $claims['company_id']
            || ($result['account_id'] ?? null) !== $claims['account_id']
            || ($result['active_role_id'] ?? null) !== $claims['active_role_id']
            || ($result['abilities'] ?? null) !== $input['abilities']) {
            throw self::invalidReceipt();
        }
        $metadata = self::metadata($result + ['name' => $input['name']]);
        if (isset($result['token'])) {
            if (!is_string($result['token']) || preg_match('/\Aflx_pat_[0-9a-f]{64}\z/', $result['token']) !== 1) {
                throw self::invalidReceipt();
            }
            $metadata['plain_text_token'] = $result['token'];
        }

        return $metadata;
    }

    /** @param array<string, mixed> $claims */
    public function revoke(array $claims, string $operationId, string $tokenId): void
    {
        $result = $this->gateway->invoke('cp.identity.revoke_token', $claims, $operationId, ['token_id' => $tokenId], $operationId);
        if (($result['token_id'] ?? null) !== $tokenId) {
            throw self::invalidReceipt();
        }

        $this->cache->forget('t:'.$claims['account_id'].':pat:'.$tokenId.':state');
    }

    /**
     * @param  array<string, mixed>  $token
     * @return array<string, mixed>
     */
    private static function metadata(array $token): array
    {
        foreach (['token_id', 'company_id', 'active_role_id'] as $field) {
            if (!is_string($token[$field] ?? null) || !OrgIdentifier::isUuidV7($token[$field])) {
                throw self::invalidReceipt();
            }
        }
        if (($token['principal_type'] ?? null) !== 'api_key' || !is_array($token['abilities'] ?? null)
            || !is_string($token['name'] ?? null) || !is_string($token['expires_at'] ?? null)) {
            throw self::invalidReceipt();
        }

        return [
            'id' => $token['token_id'],
            'name' => $token['name'],
            'token_prefix' => 'flx_pat_',
            'principal_type' => 'api_key',
            'abilities' => $token['abilities'],
            'company_id' => $token['company_id'],
            'active_role_id' => $token['active_role_id'],
            'last_used_at' => $token['last_used_at'] ?? null,
            'expires_at' => $token['expires_at'],
        ];
    }

    private static function invalidReceipt(): DomainProblem
    {
        return OrganizationProblems::fromCode('invalid_control_plane_receipt', 503, true);
    }
}
