<?php

declare(strict_types=1);

namespace FlexCrm\Tests\Feed;

use FlexChassis\Testing\ServiceComponentTestCase;
use FlexChassis\Wire\Client\{WireClient, WireTransportInterface};
use FlexChassis\Wire\Signing\{InMemoryRingNonceStore, KeyRingInterface, WireHeaderConfig, WireKey};
use FlexChassis\Wire\{WireOperation, WireOutcome, WireProtocol, WireRequest, WireResponse, WireResult};
use FlexCrm\Modules\Feed\Infrastructure\Wire\{
    EnsurePostChannelClient,
    FeedWireClient,
    ReadSubjectVisibilityClient,
    ResolveFilesPointerClient,
};
use FlexCrm\Modules\Feed\Tests\Integration\FeedPostgresFixture;
use RuntimeException;

require_once dirname(__DIR__, 5).'/modules/feed/Feed/tests/Support/FeedPostgresFixture.php';

final class PostSubjectWireTest extends ServiceComponentTestCase
{
    public function testClientsFailClosedOnPartialFailureAndDiscloseOnlyAllowedRoutes(): void
    {
        $db = $this->runtimeConnection();
        $base = FeedPostgresFixture::access($db, ['soc.post.publish_company']);
        $scope = new \FlexChassis\Kernel\Scope\ScopeContext(
            gucPrefix: $base->scope->gucPrefix,
            accountId: $base->scope->accountId,
            binding: $base->scope->binding,
            incarnation: $base->scope->incarnation,
            scopeId: $base->scope->scopeId,
            scopeMode: $base->scope->scopeMode,
            visibleScopeIds: $base->scope->visibleScopeIds,
            actorId: $base->scope->actorId,
            activeRoleId: $base->scope->activeRoleId,
            searchPath: $base->scope->searchPath,
            verifyBinding: true,
            scopeGucNoun: 'company',
            activeRoleSlug: 'company_admin',
        );
        $access = new \FlexCrm\Modules\Feed\Domain\FeedAccess($scope, ['soc.post.publish_company'], [
            'account_id' => $scope->accountId,
            'incarnation' => $scope->incarnation,
            'company_id' => $scope->scopeId,
            'company_mode' => $scope->scopeMode->value,
            'actor_id' => $scope->actorId,
            'active_role_id' => $scope->activeRoleId,
            'active_role_slug' => 'company_admin',
            'role_revision' => 1,
            'policy_epoch' => 1,
            'org_epoch' => 1,
            'access_epoch' => 1,
            'issuer_cell' => 'feed',
            'audience_cell' => 'crm',
            'issued_at_unix_ms' => (int) (microtime(true) * 1000),
            'nonce' => bin2hex(random_bytes(16)),
            'hop_count' => 0,
        ]);
        $taskOk = FeedPostgresFixture::id();
        $taskDenied = FeedPostgresFixture::id();
        $fileOk = FeedPostgresFixture::id();
        $fileFail = FeedPostgresFixture::id();
        $postId = FeedPostgresFixture::id();

        $keys = new class implements KeyRingInterface {
            private array $keys = [];

            public function signingKey(string $issuerCell): WireKey
            {
                return $this->keys[$issuerCell] ??= new WireKey('k1', random_bytes(32));
            }

            public function verificationKey(string $issuerCell, string $kid): ?WireKey
            {
                return $kid === 'k1' ? $this->signingKey($issuerCell) : null;
            }
        };
        $makeHeaders = static fn (string $cell) => new WireHeaderConfig(
            'FlexCrm',
            $cell,
            ['central', 'crm', 'files', 'messenger', 'feed', 'ai'],
            'central',
            signatureSuffix: 'Context-Sig',
            scopeIdClaim: 'company_id',
            scopeModeClaim: 'company_mode',
        );
        $feedHeaders = $makeHeaders('feed');

        $transport = new class($keys, $makeHeaders, $taskOk, $fileOk, $fileFail) implements WireTransportInterface {
            public function __construct(
                private readonly KeyRingInterface $keys,
                private readonly \Closure $makeHeaders,
                private readonly string $taskOk,
                private readonly string $fileOk,
                private readonly string $fileFail,
            ) {}

            public function send(WireRequest $request, string $audienceCell, int $timeoutMs): WireResponse
            {
                $peer = new WireProtocol(($this->makeHeaders)($audienceCell), $this->keys, nonceStore: new InMemoryRingNonceStore());
                $opName = match ($audienceCell) {
                    'crm' => str_contains($request->path, 'exists-batch') ? ReadSubjectVisibilityClient::EXISTS_BATCH_OP : ReadSubjectVisibilityClient::CHECK_BATCH_OP,
                    'files' => ResolveFilesPointerClient::OPERATION,
                    'messenger' => EnsurePostChannelClient::OPERATION,
                    default => 'test.op',
                };
                $op = new WireOperation($opName, $request->method, $request->path, mutation: $audienceCell === 'messenger');
                $call = $peer->verifyRequest($request, $op);
                $body = json_decode($request->body, true, 512, JSON_THROW_ON_ERROR);

                if ($audienceCell === 'crm' && str_contains($request->path, 'exists-batch')) {
                    return $peer->response($call, new WireResult(200, WireOutcome::Applied, false, data: (object) ['results' => (object) ['task:'.$this->taskOk => (object) ['exists' => true]]]));
                }
                if ($audienceCell === 'crm' && str_contains($request->path, 'check_batch')) {
                    return $peer->response($call, new WireResult(200, WireOutcome::Applied, false, data: (object) ['results' => (object) ['task:'.$this->taskOk => (object) ['allowed' => true]]]));
                }
                if ($audienceCell === 'files') {
                    if (($body['nodeId'] ?? null) === $this->fileFail) {
                        throw new RuntimeException('files cell unavailable');
                    }
                    if (($body['nodeId'] ?? null) === $this->fileOk) {
                        \PHPUnit\Framework\Assert::assertSame('feed_post_subject', $body['purpose'] ?? null);
                        \PHPUnit\Framework\Assert::assertSame('live', $body['mode'] ?? null);

                        return $peer->response($call, new WireResult(200, WireOutcome::Applied, false, data: (object) ['nodeId' => $this->fileOk, 'revisionId' => FeedPostgresFixture::id()]));
                    }
                }
                if ($audienceCell === 'messenger') {
                    return $peer->response($call, new WireResult(200, WireOutcome::Applied, false, data: (object) ['channel_id' => FeedPostgresFixture::id()]));
                }

                return $peer->response($call, new WireResult(403, WireOutcome::NotApplied, false, data: null));
            }
        };

        $wire = new FeedWireClient(
            new WireClient(new WireProtocol($feedHeaders, $keys), $transport, $this->app['db']->getConnections(...)),
            $feedHeaders,
        );

        $crmClient = new ReadSubjectVisibilityClient($wire);
        $crmResult = $crmClient->checkBatch($access, [
            ['subject_company_id' => $access->companyId(), 'subject_type' => 'task', 'subject_id' => $taskOk],
            ['subject_company_id' => $access->companyId(), 'subject_type' => 'task', 'subject_id' => $taskDenied],
        ]);
        self::assertTrue($crmResult['task:'.$taskOk]['allowed']);
        self::assertSame('/work/tasks/'.$taskOk, $crmResult['task:'.$taskOk]['route']);
        self::assertFalse($crmResult['task:'.$taskDenied]['allowed']);
        self::assertNull($crmResult['task:'.$taskDenied]['route']);

        $filesClient = new ResolveFilesPointerClient($wire);
        $okPointer = $filesClient->resolve($access, $fileOk);
        self::assertTrue($okPointer['allowed']);
        self::assertSame('/work/files/nodes/'.$fileOk, $okPointer['route']);

        $failedPointer = $filesClient->resolve($access, $fileFail);
        self::assertFalse($failedPointer['allowed']);
        self::assertNull($failedPointer['route']);

        $channelClient = new EnsurePostChannelClient($wire);
        $channel = $channelClient->ensure($access, $postId, 'f51-ch-'.bin2hex(random_bytes(4)));
        self::assertNotEmpty($channel['channel_id']);
    }
}
