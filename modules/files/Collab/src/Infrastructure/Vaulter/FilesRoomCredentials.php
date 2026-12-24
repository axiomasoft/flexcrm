<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Collab\Infrastructure\Vaulter;

use Firebase\JWT\JWT;
use FlexChassis\Kernel\Scope\SchemaSearchPath;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Kernel\Scope\TenantBindingExpectation;
use FlexCrm\Modules\Collab\Domain\Revocation\FourVector;
use FlexCrm\Modules\Collab\Domain\Revocation\PermissionScope;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\Encryption\Encrypter;
use InvalidArgumentException;
use JsonException;
use LogicException;
use Vaulter\Collaboration\Configuration\CollaborationOptions;
use Vaulter\Collaboration\RoomTokens;

final readonly class FilesRoomCredentials
{
    public function __construct(
        private CollaborationOptions $options,
        private RoomTokens $tokens,
        private Encrypter $encryption,
    ) {}

    public function bindScope(string $token, ScopeContext $scope): string
    {
        $binding = $scope->binding ?? throw new LogicException('A tenant binding is required for a room credential.');
        if ($scope->accountId === '' || $scope->incarnation === '' || $binding->resourceRef === '' || $binding->recoveryGeneration === '') {
            throw new LogicException('A complete tenant binding is required for a room credential.');
        }
        $claims = self::claims($token);
        if (($claims['tenant'] ?? null) !== $scope->scopeId || ($claims['sub'] ?? null) !== $scope->actorId) {
            throw new LogicException('A room credential must match the verified Files scope.');
        }
        $claims['files_scope'] = $this->encryption->encrypt(json_encode([
            'account' => $scope->accountId,
            'incarnation' => $scope->incarnation,
            'role' => $scope->activeRoleId,
            'role_slug' => $scope->activeRoleSlug,
            'resource' => $binding->resourceRef,
            'recovery' => $binding->recoveryGeneration,
        ], JSON_THROW_ON_ERROR), false);
        $claims['profile'] = 'strict';

        $key = $this->options->hubJwtSigningKey() ?? throw new LogicException('A JWT signing key is required.');

        return JWT::encode($claims, $key->reveal(), 'HS256', $this->options->hubJwtActiveKid());
    }

    public function verify(?string $token): FilesRoomCredential
    {
        if (!is_string($token) || strlen($token) > 8192 || ($call = $this->tokens->verify($token, CollaborationOptions::JWT_PROTOCOL)) === null
            || $call->profile !== 'strict' || $call->principal->type !== 'org_user' || !PermissionScope::isUuid($call->principal->id)
            || !PermissionScope::isUuid($call->tenant) || !PermissionScope::isUuid($call->ref->driveId)
            || !PermissionScope::isUuid($call->ref->nodeId)) {
            throw new AuthenticationException('Invalid Files room credential.');
        }

        try {
            $claims = self::claims($token);
            $sealedScope = $claims['files_scope'] ?? null;
            if (!is_string($sealedScope)) {
                throw new InvalidArgumentException('A sealed Files room scope is required.');
            }
            $fields = json_decode($this->encryption->decrypt($sealedScope, false), true, flags: JSON_THROW_ON_ERROR);
            if (!is_array($fields) || !PermissionScope::isUuid($fields['role'] ?? null)
                || ($claims['exp'] - $claims['iat']) > 300) {
                throw new InvalidArgumentException('Malformed Files room scope.');
            }
            foreach (['account', 'incarnation', 'resource', 'recovery'] as $name) {
                if (!is_string($fields[$name] ?? null) || $fields[$name] === '') {
                    throw new InvalidArgumentException('Missing Files room scope field.');
                }
            }
            $scope = new ScopeContext(
                gucPrefix: 'flexcrm',
                accountId: $fields['account'],
                incarnation: $fields['incarnation'],
                scopeId: $call->tenant,
                scopeMode: ScopeMode::Scoped,
                visibleScopeIds: [$call->tenant],
                actorId: $call->principal->id,
                activeRoleId: $fields['role'],
                searchPath: SchemaSearchPath::from(['files', 'ext']),
                activeRoleSlug: $fields['role_slug'] ?? null,
                scopeGucNoun: 'company',
                binding: new TenantBindingExpectation($fields['resource'], $fields['incarnation'], $fields['recovery']),
                statementTimeoutMs: 2000,
            );

            return new FilesRoomCredential($call, $scope, FourVector::fromClaim($claims['permissions_version'] ?? null));
        } catch (DecryptException|InvalidArgumentException|JsonException|\TypeError) {
            throw new AuthenticationException('Invalid Files room credential.');
        }
    }

    /** @return array<string, mixed> */
    private static function claims(string $token): array
    {
        $payload = explode('.', $token)[1] ?? '';
        $claims = json_decode(JWT::urlsafeB64Decode($payload), true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($claims)) {
            throw new InvalidArgumentException('Invalid collaboration token claims.');
        }

        return $claims;
    }
}
