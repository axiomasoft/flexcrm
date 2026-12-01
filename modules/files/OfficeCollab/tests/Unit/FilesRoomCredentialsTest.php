<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OfficeCollab\Tests;

use Firebase\JWT\JWT;
use FlexCrm\Modules\DocumentVault\Tests\FilesTestScope;
use FlexCrm\Modules\OfficeCollab\Infrastructure\Vaulter\FilesRoomCredentials;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Encryption\Encrypter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Vaulter\Collaboration\CollaborationCallResolver;
use Vaulter\Collaboration\Configuration\CollaborationOptions;
use Vaulter\Collaboration\Revocation\PermissionVersions;
use Vaulter\Collaboration\RoomTokens;

final class FilesRoomCredentialsTest extends TestCase
{
    private const string KEY = '0123456789abcdef0123456789abcdef';
    private const string DRIVE = '0194f3a0-0005-7000-8000-000000000011';
    private const string NODE = '0194f3a0-0005-7000-8000-000000000012';

    public function testVerifiedRoomBindsTheCompanyAndFourVector(): void
    {
        [$credentials, $token] = $this->credential();
        $bound = $credentials->bindScope($token, FilesTestScope::forCompany());
        $claims = json_decode(JWT::urlsafeB64Decode(explode('.', $bound)[1]), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsString($claims['files_scope']);
        self::assertStringNotContainsString('pg/test', $claims['files_scope']);
        $proof = $credentials->verify($bound);
        self::assertSame(FilesTestScope::COMPANY, $proof->scope->scopeId);
        self::assertSame(FilesTestScope::ROLE, $proof->scope->activeRoleId);
        self::assertSame(FilesTestScope::ACTOR, $proof->scope->actorId);
        self::assertSame(['drive' => 1, 'node' => 2, 'subject' => 3, 'global' => 4], $proof->version->toArray());
    }

    #[DataProvider('invalidProofs')]
    public function testRoomCredentialFailsClosed(string $kind): void
    {
        [$credentials, $token] = $this->credential($kind === 'long' ? 301 : 300);
        if ($kind !== 'unbound') {
            $token = $credentials->bindScope($token, FilesTestScope::forCompany());
        }
        if ($kind === 'modified') {
            [$header, $payload, $signature] = explode('.', $token);
            $claims = json_decode(JWT::urlsafeB64Decode($payload), true, flags: JSON_THROW_ON_ERROR);
            $claims['files_scope'] = 'altered-scope';
            $token = $header.'.'.JWT::urlsafeB64Encode(json_encode($claims, JSON_THROW_ON_ERROR)).'.'.$signature;
        }
        $this->expectException(AuthenticationException::class);
        $credentials->verify($token);
    }

    public static function invalidProofs(): array
    {
        return [['unbound'], ['modified'], ['long']];
    }

    private function credential(int $ttl = 300): array
    {
        $options = CollaborationOptions::fromArray(['hub' => [
            'issuer' => 'flexcrm-office-files', 'jwt_keys' => ['active' => self::KEY], 'jwt_active_kid' => 'active',
        ]]);
        $versions = new ReflectionClass(PermissionVersions::class)->newInstanceWithoutConstructor();
        $tokens = new RoomTokens($options, $versions, new CollaborationCallResolver($options));
        $now = time();
        $jwt = JWT::encode([
            'iss' => 'flexcrm-office-files', 'aud' => CollaborationOptions::JWT_AUDIENCE,
            'sub' => FilesTestScope::ACTOR, 'sub_type' => 'org_user', 'protocol' => 'yjs/2',
            'tenant' => FilesTestScope::COMPANY, 'document_id' => self::NODE, 'drive_id' => self::DRIVE,
            'room' => $options->room(self::DRIVE, self::NODE, 1),
            'state_format' => 'yjs', 'scope' => 'write', 'generation' => 1, 'schema_version' => 1,
            'permissions_version' => ['drive' => 1, 'node' => 2, 'subject' => 3, 'global' => 4],
            'iat' => $now, 'nbf' => $now, 'exp' => $now + $ttl, 'jti' => 'room-token',
        ], self::KEY, 'HS256', 'active');

        return [new FilesRoomCredentials($options, $tokens, new Encrypter(random_bytes(32), 'AES-256-CBC')), $jwt];
    }
}
