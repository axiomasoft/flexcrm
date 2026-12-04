<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Collab\Tests;

use Firebase\JWT\JWT;
use FlexChassis\Kernel\Entitlements\TariffGatePort;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Testing\ServiceComponentTestCase;
use FlexChassis\Wire\Server\AuthorizerInterface;
use FlexChassis\Wire\Server\AuthzSnapshot;
use FlexChassis\Wire\Server\EpochFenceReaderInterface;
use FlexChassis\Wire\Server\WireCommandStore;
use FlexChassis\Wire\Server\WireKernel;
use FlexChassis\Wire\Signing\WireContext;
use FlexChassis\Wire\Signing\WireHeaderConfig;
use FlexChassis\Wire\Tests\Support\WireFixture;
use FlexChassis\Wire\WireOperation;
use FlexChassis\Wire\WireProtocol;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\OfficeFilesTransactionContext;
use FlexCrm\Modules\DocumentVault\Tests\FilesTestScope;
use FlexCrm\Modules\Collab\Domain\Revocation\FourVector;
use FlexCrm\Modules\Collab\Infrastructure\Vaulter\FilesRoomCredentials;
use FlexCrm\Modules\Collab\Presentation\Wire\BumpPermissionVersionWireHandler;
use Illuminate\Database\Connection;
use Illuminate\Contracts\Redis\Factory;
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
        $this->switchRoleOverWire($db, $scope);
        $redis = $this->app->make(Factory::class)->connection('collab_control');
        $key = 'vaulter:collab:pv:'.$company;
        self::assertSame(['subject:org_user:'.FilesTestScope::ACTOR => '1'], $redis->hgetall($key));
        self::assertGreaterThan(300, $redis->ttl($key));
        self::assertLessThanOrEqual(360, $redis->ttl($key));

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

    private function switchRoleOverWire(Connection $db, ScopeContext $scope): void
    {
        $keys = new WireFixture();
        $sender = new WireProtocol(new WireHeaderConfig('FlexCrm', 'crm', ['central', 'crm', 'files', 'messenger', 'feed', 'ai'], 'central', signatureSuffix: 'Context-Sig'), $keys);
        $receiver = new WireProtocol(new WireHeaderConfig('FlexCrm', 'files', ['central', 'crm', 'files', 'messenger', 'feed', 'ai'], 'central', signatureSuffix: 'Context-Sig'), $keys);
        $authorizer = $this->createStub(AuthorizerInterface::class);
        $authorizer->method('authorize')->willReturn(new AuthzSnapshot(42, 3, 17, 5));
        $this->app->instance(WireKernel::class, new WireKernel(
            $receiver, $db, new WireCommandStore('files', 'files_wire_commands', false), $authorizer,
            $this->createStub(EpochFenceReaderInterface::class),
            static fn (): ScopeContext => OfficeFilesTransactionContext::forCompany($scope),
        ));
        $operation = new WireOperation(BumpPermissionVersionWireHandler::OPERATION, 'POST', BumpPermissionVersionWireHandler::PATH);
        $context = WireContext::fromClaims(array_replace(WireFixture::claims(), [
            'account_id' => $scope->accountId, 'company_id' => $scope->scopeId, 'incarnation' => $scope->incarnation,
            'actor_id' => $scope->actorId, 'active_role_id' => $scope->activeRoleId, 'active_role_slug' => $scope->activeRoleSlug,
            'issuer_cell' => 'crm', 'audience_cell' => 'files',
        ]), $sender->headers);
        $id = (string) Str::uuid7();
        $body = json_encode(['scope_vector' => 'subject', 'target_id' => $scope->actorId], JSON_THROW_ON_ERROR);
        $request = $sender->request($operation, $context, $id, 'p53:'.$id, $body, 1000, WireFixture::TRACE);
        $headers = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];
        foreach ($request->headers as $name => $value) {
            $headers['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
        }
        $this->call('POST', $request->path, [], [], [], $headers, $request->body)->assertOk();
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
