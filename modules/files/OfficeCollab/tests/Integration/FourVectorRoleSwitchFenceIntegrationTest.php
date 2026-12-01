<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OfficeCollab\Tests;

use Firebase\JWT\JWT;
use FlexChassis\Kernel\Ports\TariffGatePort;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Testing\ServiceComponentTestCase;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\OfficeFilesTransactionContext;
use FlexCrm\Modules\DocumentVault\Tests\FilesTestScope;
use FlexCrm\Modules\OfficeCollab\Domain\Revocation\FourVector;
use FlexCrm\Modules\OfficeCollab\Domain\Revocation\PermissionScope;
use FlexCrm\Modules\OfficeCollab\Domain\Revocation\PermissionVersionsRepository;
use FlexCrm\Modules\OfficeCollab\Infrastructure\Vaulter\FilesRoomCredentials;
use Illuminate\Database\Connection;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Vaulter\Collaboration\CollaborationCallResolver;
use Vaulter\Collaboration\Configuration\CollaborationOptions;

final class FourVectorRoleSwitchFenceIntegrationTest extends ServiceComponentTestCase
{
    public function testRoleSwitchFencesHandshakeAppendAndCommandAndRechecksLiveSession(): void
    {
        $scope = FilesTestScope::forCompany((string) Str::uuid7());
        $company = $scope->scopeId;
        $drive = (string) Str::uuid7();
        $node = (string) Str::uuid7();
        $version = new FourVector(0, 0, 0, 0);
        [$room, $token] = $this->credential($scope, $drive, $node, $version);

        $db = $this->runtimeConnection();
        $transaction = $this->app->make(OfficeFilesTransactionContext::class);
        $versions = $this->app->make(PermissionVersionsRepository::class);
        $transaction->run($db, $scope, static function (Connection $scoped) use ($versions, $company): void {
            $bump = $versions->bump($scoped, $company, PermissionScope::forVector('subject', FilesTestScope::ACTOR, 'org_user'));
            self::assertSame(1, $bump->version);
        });

        $tariff = $this->createStub(TariffGatePort::class);
        $tariff->method('hasFeature')->willReturn(true);
        $this->app->instance(TariffGatePort::class, $tariff);
        $this->app->make('config')->set([
            'cache.default' => 'array',
            'cache.stores.redis' => ['driver' => 'array'],
        ]);

        foreach ([
            'authenticate' => ['room' => $room, 'strict_capable' => true],
            'append' => ['room' => $room, 'payload' => base64_encode('edit'), 'pv' => $version->toArray()],
            'commands/settle' => ['document_id' => $node, 'generation' => 1, 'pv' => $version->toArray()],
        ] as $route => $body) {
            $this->hubCall($route, $body, $token)->assertStatus(409)->assertJsonPath('code', 'STALE_PERMISSION_VERSION');
        }

        $this->hubCall('recheck', ['connections' => [['id' => 'live', 'token' => $token]]])
            ->assertOk()->assertJsonPath('results.0.access', 'none')->assertJsonPath('results.0.reason', 'revoked');

        $transaction->run($db, $scope, static function (Connection $scoped): void {
            self::assertSame(0, $scoped->table('files.v_collaboration_updates')->count());
        });
    }

    /** @return array{string,string} */
    private function credential(ScopeContext $scope, string $drive, string $node, FourVector $version): array
    {
        $options = $this->app->make(CollaborationOptions::class);
        $room = $options->room($drive, $node, 1);
        $now = time();
        $token = JWT::encode([
            'iss' => $options->hubIssuer(), 'aud' => CollaborationOptions::JWT_AUDIENCE,
            'sub' => $scope->actorId, 'sub_type' => 'org_user', 'protocol' => 'yjs/2',
            'tenant' => $scope->scopeId, 'document_id' => $node, 'drive_id' => $drive,
            'room' => $room, 'state_format' => 'yjs', 'scope' => 'write', 'generation' => 1,
            'schema_version' => 1, 'permissions_version' => $version->toArray(),
            'iat' => $now, 'nbf' => $now, 'exp' => $now + 300, 'jti' => (string) Str::uuid7(),
        ], $options->hubJwtSigningKey()->reveal(), 'HS256', $options->hubJwtActiveKid());

        return [$room, $this->app->make(FilesRoomCredentials::class)->bindScope($token, $scope)];
    }

    private function hubCall(string $route, array $input, ?string $token = null): TestResponse
    {
        $body = json_encode($input, JSON_THROW_ON_ERROR);
        $timestamp = time();
        $secret = $this->app->make(CollaborationOptions::class)->hubWebhookSecret()->reveal();
        $headers = [
            'HTTP_X_VAULTER_COLLAB_TIMESTAMP' => (string) $timestamp,
            'HTTP_X_VAULTER_COLLAB_SIGNATURE' => CollaborationCallResolver::signature($body, $secret, $timestamp),
            'HTTP_X_VAULTER_COLLAB_PROTOCOL' => '2',
            'HTTP_ACCEPT' => 'application/json',
            'CONTENT_TYPE' => 'application/json',
            'CONTENT_LENGTH' => (string) strlen($body),
        ];
        if ($token !== null) {
            $headers['HTTP_AUTHORIZATION'] = 'Bearer '.$token;
        }

        return $this->call('POST', '/api/vaulter/v1/collaboration/hub/'.$route, [], [], [], $headers, $body);
    }
}
