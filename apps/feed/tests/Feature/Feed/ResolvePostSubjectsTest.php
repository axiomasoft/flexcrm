<?php

declare(strict_types=1);

namespace FlexCrm\Tests\Feed;

use FlexChassis\Testing\ServiceComponentTestCase;
use FlexChassis\Wire\Client\{WireClient, WireTransportInterface};
use FlexChassis\Wire\Signing\{InMemoryRingNonceStore, KeyRingInterface, WireHeaderConfig, WireKey};
use FlexChassis\Wire\{WireOperation, WireOutcome, WireProtocol, WireRequest, WireResponse, WireResult};
use FlexCrm\Modules\Feed\Application\Actions\ResolvePostSubjectsAction;
use FlexCrm\Modules\Feed\Application\Dtos\ResolvePostSubjectsInput;
use FlexCrm\Modules\Feed\Application\Ports\{FeedEntitlements, FeedPublication, FeedTransaction};
use FlexCrm\Modules\Feed\Contracts\FeedPost;
use FlexCrm\Modules\Feed\Domain\FeedAccess;
use FlexCrm\Modules\Feed\Infrastructure\Repositories\ResolvePostSubjectsRepository;
use FlexCrm\Modules\Feed\Infrastructure\Wire\{FeedWireClient, ReadSubjectVisibilityClient, ResolveFilesPointerClient};
use FlexCrm\Modules\Feed\Tests\Integration\FeedPostgresFixture;

require_once dirname(__DIR__, 5).'/modules/feed/Feed/tests/Support/FeedPostgresFixture.php';

final class ResolvePostSubjectsTest extends ServiceComponentTestCase
{
    public function testResolvesOnlyAllowedSubjectsOutsideDatabaseTransaction(): void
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
        $access = new FeedAccess($scope, ['soc.post.publish_company'], [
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
        $foreign = FeedPostgresFixture::access($db, ['soc.post.publish_company']);
        $tx = $this->app->make(FeedTransaction::class);
        $publication = $this->app->make(FeedPublication::class);

        $postId = FeedPostgresFixture::id();
        $allowedTaskId = FeedPostgresFixture::id();
        $deniedTaskId = FeedPostgresFixture::id();
        $allowedFileId = FeedPostgresFixture::id();
        $foreignFileId = FeedPostgresFixture::id();

        $post = new FeedPost(
            $postId,
            'post',
            'Post with subjects',
            'Body',
            'company.feed',
            $access->companyId(),
            null,
            false,
        );

        $tx->run($access->scope, static function () use (
            $publication,
            $access,
            $foreign,
            $post,
            $allowedTaskId,
            $deniedTaskId,
            $allowedFileId,
            $foreignFileId,
        ): void {
            $publication->add($access, $post, 'sockit', FeedPostgresFixture::id(), null);
            $publication->addSubjects($access, $post, [
                ['subject_company_id' => $access->companyId(), 'subject_type' => 'task', 'subject_id' => $allowedTaskId],
                ['subject_company_id' => $access->companyId(), 'subject_type' => 'task', 'subject_id' => $deniedTaskId],
                ['subject_company_id' => $access->companyId(), 'subject_type' => 'file', 'subject_id' => $allowedFileId],
            ]);
        });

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
        $txLevelsDuringWire = [];

        $transport = new class($db, $keys, $makeHeaders, $allowedTaskId, $allowedFileId, $txLevelsDuringWire) implements WireTransportInterface {
            public array $levels;

            public function __construct(
                private readonly \Illuminate\Database\Connection $db,
                private readonly KeyRingInterface $keys,
                private readonly \Closure $makeHeaders,
                private readonly string $allowedTaskId,
                private readonly string $allowedFileId,
                array &$levels,
            ) {
                $this->levels = &$levels;
            }

            public function send(WireRequest $request, string $audienceCell, int $timeoutMs): WireResponse
            {
                $this->levels[] = $this->db->transactionLevel();
                $peer = new WireProtocol(($this->makeHeaders)($audienceCell), $this->keys, nonceStore: new InMemoryRingNonceStore());
                $opName = $audienceCell === 'crm'
                    ? (str_contains($request->path, 'exists-batch') ? ReadSubjectVisibilityClient::EXISTS_BATCH_OP : ReadSubjectVisibilityClient::CHECK_BATCH_OP)
                    : ResolveFilesPointerClient::OPERATION;
                $op = new WireOperation($opName, $request->method, $request->path, mutation: false);
                $call = $peer->verifyRequest($request, $op);
                $body = json_decode($request->body, true, 512, JSON_THROW_ON_ERROR);

                if ($audienceCell === 'crm' && str_contains($request->path, 'exists-batch')) {
                    return $peer->response($call, new WireResult(200, WireOutcome::Applied, false, data: (object) ['results' => (object) ['task:'.$this->allowedTaskId => (object) ['exists' => true]]]));
                }
                if ($audienceCell === 'crm' && str_contains($request->path, 'check_batch')) {
                    return $peer->response($call, new WireResult(200, WireOutcome::Applied, false, data: (object) ['results' => (object) ['task:'.$this->allowedTaskId => (object) ['allowed' => true]]]));
                }
                if ($audienceCell === 'files' && ($body['nodeId'] ?? null) === $this->allowedFileId) {
                    return $peer->response($call, new WireResult(200, WireOutcome::Applied, false, data: (object) ['nodeId' => $this->allowedFileId, 'revisionId' => FeedPostgresFixture::id()]));
                }

                return $peer->response($call, new WireResult(403, WireOutcome::NotApplied, false, data: null));
            }
        };

        $wire = new FeedWireClient(
            new WireClient(new WireProtocol($feedHeaders, $keys), $transport, $this->app['db']->getConnections(...)),
            $feedHeaders,
        );

        $entitlements = new class implements FeedEntitlements {
            public function requireFeature(FeedAccess $access, string $feature): void {}

            public function limit(FeedAccess $access, string $metric): ?string
            {
                return null;
            }
        };

        $action = new ResolvePostSubjectsAction(
            $tx,
            $this->app->make(ResolvePostSubjectsRepository::class),
            $entitlements,
            new ReadSubjectVisibilityClient($wire),
            new ResolveFilesPointerClient($wire),
        );

        $resolved = $action->handle($access, new ResolvePostSubjectsInput([$postId]));

        self::assertArrayHasKey($postId, $resolved);
        $ids = array_column($resolved[$postId], 'subject_id');
        self::assertContains($allowedTaskId, $ids);
        self::assertContains($allowedFileId, $ids);
        self::assertNotContains($deniedTaskId, $ids);
        self::assertNotContains($foreignFileId, $ids);
        self::assertNotEmpty($txLevelsDuringWire);
        foreach ($txLevelsDuringWire as $level) {
            self::assertSame(0, $level, 'Remote Wire checks must execute outside any DB transaction.');
        }

        // Foreign company cannot see subjects of another company's post under RLS.
        $foreignResolved = $action->handle($foreign, new ResolvePostSubjectsInput([$postId]));
        self::assertSame([], $foreignResolved[$postId]);
    }
}
