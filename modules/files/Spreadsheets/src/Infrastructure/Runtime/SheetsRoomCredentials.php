<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Spreadsheets\Infrastructure\Runtime;

use Firebase\JWT\JWT;
use FlexChassis\Kernel\Scope\SchemaSearchPath;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Kernel\Scope\TenantBindingExpectation;
use FlexCrm\Modules\Spreadsheets\Domain\Problems\SpreadsheetsProblems;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Support\Str;
use InvalidArgumentException;
use JsonException;
use LogicException;
use TypeError;
use Vaulter\Collaboration\Configuration\CollaborationOptions;
use Vaulter\Collaboration\RoomTokens;
use Vaulter\Sheets\Realtime\WorkbookRoomDriver;

final readonly class SheetsRoomCredentials
{
    public function __construct(
        private CollaborationOptions $options,
        private RoomTokens $tokens,
        private Encrypter $encryption,
    ) {}

    public function bindScope(string $token, ScopeContext $scope): string
    {
        $binding = $scope->binding ?? throw new LogicException('A tenant binding is required for a sheet room credential.');
        $claims = self::claims($token);
        if (($claims['tenant'] ?? null) !== $scope->scopeId || ($claims['sub'] ?? null) !== $scope->actorId) {
            throw new LogicException('A sheet room credential must match the verified Files scope.');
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

    public function verify(?string $token): SheetsRoomCredential
    {
        if (!is_string($token) || strlen($token) > 8192
            || ($call = $this->tokens->verify($token, WorkbookRoomDriver::VERSION)) === null
            || $call->profile !== 'strict'
            || $call->principal->type !== 'org_user'
            || !Str::isUuid($call->principal->id)
            || !Str::isUuid($call->tenant)
            || !Str::isUuid($call->ref->driveId)
            || !Str::isUuid($call->ref->nodeId)) {
            throw SpreadsheetsProblems::fromCode('room_credential_invalid', 401);
        }

        try {
            $claims = self::claims($token);
            $sealedScope = $claims['files_scope'] ?? null;
            if (!is_string($sealedScope) || !is_int($claims['exp'] ?? null) || !is_int($claims['iat'] ?? null)
                || ($claims['exp'] - $claims['iat']) > 300) {
                throw new InvalidArgumentException('Malformed sheet room credential claims.');
            }
            $fields = json_decode($this->encryption->decrypt($sealedScope, false), true, flags: JSON_THROW_ON_ERROR);
            if (!is_array($fields) || !Str::isUuid((string) ($fields['role'] ?? ''))) {
                throw new InvalidArgumentException('Malformed sealed Files room scope.');
            }
            foreach (['account', 'incarnation', 'resource', 'recovery'] as $name) {
                if (!is_string($fields[$name] ?? null) || $fields[$name] === '') {
                    throw new InvalidArgumentException('Missing sealed Files room scope field.');
                }
            }
            $permissions = self::parsePermissions($claims['permissions_version'] ?? null);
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
                activeRoleSlug: is_string($fields['role_slug'] ?? null) ? $fields['role_slug'] : null,
                scopeGucNoun: 'company',
                binding: new TenantBindingExpectation($fields['resource'], $fields['incarnation'], $fields['recovery']),
                statementTimeoutMs: 2000,
            );

            return new SheetsRoomCredential($call, $scope, $permissions);
        } catch (DecryptException|InvalidArgumentException|JsonException|TypeError) {
            throw SpreadsheetsProblems::fromCode('room_credential_invalid', 401);
        }
    }

    /** @return array<string, mixed> */
    private static function claims(string $token): array
    {
        $payload = explode('.', $token)[1] ?? '';
        $claims = json_decode(JWT::urlsafeB64Decode($payload), true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($claims)) {
            throw new InvalidArgumentException('Invalid sheet token claims.');
        }

        return $claims;
    }

    /** @return array{global:int,drive:int,node:int,subject:int} */
    private static function parsePermissions(mixed $raw): array
    {
        if (!is_array($raw) || count($raw) !== 4) {
            throw new InvalidArgumentException('Invalid 4-vector permissions version.');
        }
        $parsed = [];
        foreach (['global', 'drive', 'node', 'subject'] as $key) {
            $value = $raw[$key] ?? null;
            if (!is_int($value) || $value < 0 || $value > 9_007_199_254_740_991) {
                throw new InvalidArgumentException('Invalid permission version coordinate.');
            }
            $parsed[$key] = $value;
        }

        return $parsed;
    }
}
