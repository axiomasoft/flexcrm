<?php

declare(strict_types=1);

namespace FlexCrm\Tests\Feed;

use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Scope\TenantBindingExpectation;
use FlexChassis\Testing\{ServiceComponentTestCase, TestGuardConfig};
use FlexCrm\Modules\Audit\Domain\AuditAccess;
use FlexCrm\Modules\Audit\Tests\Support\AuditFixture;
use FlexCrm\Modules\Feed\Application\Ports\{FeedPublication, FeedTransaction};
use FlexCrm\Modules\Feed\Contracts\{FeedPost, FeedStreamQuery};
use FlexCrm\Modules\Feed\Domain\FeedAccess;
use FlexCrm\Modules\Feed\Tests\Integration\FeedPostgresFixture;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Testing\TestResponse;
use Tenant\Contracts\Runtime\TenantRuntime;
use Tenant\Enums\ContextKind;

require_once dirname(__DIR__, 5).'/modules/feed/Audit/tests/Support/AuditFixture.php';
require_once dirname(__DIR__, 5).'/modules/feed/Feed/tests/Support/FeedPostgresFixture.php';

final class WorkspaceAudienceIsolationTest extends ServiceComponentTestCase
{
    private const string ROLE = '0194f3a0-0006-7000-8000-000000000007';
    private const string POSTS = '/api/v1/feed/posts';

    private string $keys;

    public function createApplication(): Application
    {
        $this->keys = sys_get_temp_dir().'/workspace-'.bin2hex(random_bytes(12));
        $previous = getenv('FEED_ENTITLEMENT_KEY_DIR');
        putenv('FEED_ENTITLEMENT_KEY_DIR='.$this->keys);
        try {
            return parent::createApplication();
        } finally {
            putenv($previous === false ? 'FEED_ENTITLEMENT_KEY_DIR' : 'FEED_ENTITLEMENT_KEY_DIR='.$previous);
        }
    }

    public function testTheStreamSearchAndDirectReadShareAnAudienceAndRejectAuditOnlyAccess(): void
    {
        $db = $this->runtimeConnection();
        $binding = $db->selectOne(<<<'SQL'
            SELECT account_id, resource_ref, incarnation, recovery_generation
            FROM public.tenant_binding WHERE singleton AND owner_id = 'tenant-postgres' AND plane_kind = 'tenant_data'
            SQL);
        self::assertSame(AuditFixture::ACCOUNT, $binding->account_id);
        $this->app['config']->set('runtime.tenant_binding', (array) $binding);
        $this->enableFeature($binding->account_id);

        $second = FeedPostgresFixture::access($db, ['soc.post.publish_company'], AuditFixture::FOREIGN_COMPANY, AuditFixture::ACTOR);
        $first = new FeedAccess(AuditFixture::scope($second->scope->binding, role: self::ROLE), ['soc.post.publish_company']);
        $publication = $this->app->make(FeedPublication::class);
        $tx = $this->app->make(FeedTransaction::class);
        $stream = $this->app->make(FeedStreamQuery::class);
        $marker = 'workspace'.bin2hex(random_bytes(6));
        $seed = static function (FeedAccess $access) use ($publication, $tx, $marker): FeedPost {
            $post = new FeedPost(FeedPostgresFixture::id(), 'post', $marker, bin2hex(random_bytes(12)),
                'company.feed', $access->companyId(), null, false);
            $tx->run($access->scope, static function () use ($publication, $access, $post): void {
                $publication->add($access, $post, 'sockit', FeedPostgresFixture::id(), null);
            });

            return $post;
        };
        $command = ['kind' => 'post', 'title' => 'title-'.bin2hex(random_bytes(6)), 'surface' => 'company.feed'];
        $this->requestAs($first, payload: $command + ['target_id' => $second->companyId()])
            ->assertForbidden()->assertJsonPath('error_code', 'feed.access_denied')->assertJsonMissingPath('post_id');
        // F5.1 owns publication after SocKit owner transactions (F5.8). No projection should survive a refusal.
        $this->requestAs($first, payload: $command + ['target_id' => $first->companyId()])
            ->assertStatus(503)->assertJsonPath('error_code', 'feed.sockit_publish_failed')->assertJsonMissingPath('post_id');
        $this->requestAs($first, $command['title'])->assertOk()->assertJsonPath('items', []);
        $this->requestAs($second, $command['title'])->assertOk()->assertJsonPath('items', []);
        $own = $seed($first);
        $other = $seed($second);

        $this->getJson(self::POSTS, ['FlexCrm-Company-Id' => AuditFixture::COMPANY, 'FlexCrm-Active-Role' => self::ROLE])
            ->assertForbidden()->assertJsonPath('error_code', 'tenant_context_denied');
        $stale = new TenantBindingExpectation($binding->resource_ref, $binding->incarnation, 'stale');
        $this->requestAs(new FeedAccess(AuditFixture::scope($stale, role: self::ROLE), []))
            ->assertStatus(503)->assertJsonPath('error_code', 'tenant_binding_unavailable')->assertJsonMissingPath('items');
        $audit = new AuditAccess($first->scope, ['integrations.webhook.manage']);
        $this->requestAs($audit, path: '/api/v1/webhooks/subscriptions')->assertOk()->assertJsonStructure(['items', 'next_cursor']);
        $this->requestAs($audit)
            ->assertForbidden()->assertJsonPath('error_code', 'feed.access_denied')->assertJsonMissingPath('items');
        foreach ([[$first, $own, $other], [$second, $other, $own], [$first, $own, $other]] as [$access, $visible, $hidden]) {
            foreach ([null, $marker] as $query) {
                $page = $this->requestAs($access, $query)->assertOk()->assertDontSee($hidden->id)->assertDontSee($hidden->body);
                $rows = array_filter($page->json('items'), static fn (array $row): bool => $row['title'] === $marker);
                self::assertSame([$visible->id], array_column($rows, 'post_id'));
                self::assertSame([$access->companyId()], array_column($rows, 'company_id'));
                if ($query !== null) {
                    $page->assertJsonCount(1, 'items');
                }
            }
            $tx->run($access->scope, static function () use ($access, $stream, $visible, $hidden): void {
                self::assertSame($visible->body, $stream->find($access, $visible->id)['body_plain']);
                self::assertNull($stream->find($access, $hidden->id));
                self::assertSame([$visible->id], array_keys($stream->batchMeta($access, [$visible->id, $hidden->id])));
            });
        }
    }

    // The host supplies the owner-specific principal. The kernel still verifies tenant binding and entitlement.
    private function requestAs(
        FeedAccess|AuditAccess $principal,
        ?string $query = null,
        ?array $payload = null,
        string $path = self::POSTS,
    ): TestResponse {
        $request = Request::create($path, $payload === null ? 'GET' : 'POST',
            $query === null ? [] : ['q' => $query], server: [
                'HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json',
                'HTTP_FLEXCRM_COMPANY_ID' => AuditFixture::COMPANY, 'HTTP_FLEXCRM_ACTIVE_ROLE' => self::ROLE,
            ],
            content: $payload === null ? null : json_encode($payload, JSON_THROW_ON_ERROR));
        $request->attributes->set($principal::class, $principal);
        $kernel = $this->app->make(Kernel::class);
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);
        self::assertSame(ContextKind::Missing, $this->app->make(TenantRuntime::class)->current()->kind);

        return TestResponse::fromBaseResponse($response);
    }

    private function enableFeature(string $account): void
    {
        $config = $this->app['config'];
        TestGuardConfig::forPrefix('flexcrm')->assertEnvironmentAndHost($config->get('database.redis.central.host'));
        $config->set('database.redis.central.prefix', basename($this->keys).':');
        $pair = sodium_crypto_sign_keypair();
        mkdir($this->keys, 0700);
        file_put_contents($this->keys.'/keys.json', json_encode(['keys' => ['workspace' => [
            'status' => 'active', 'public_key' => base64_encode(sodium_crypto_sign_publickey($pair)),
        ]]], JSON_THROW_ON_ERROR));
        $now = time();
        $jcs = new JcsCanonicalizer();
        $snapshot = [
            'schema_version' => 1, 'account_id' => $account, 'policy_epoch' => 3,
            'key_id' => 'workspace', 'signing_alg' => 'Ed25519',
            'features' => ['soc.feed.enabled' => true, 'audit.webhooks.enabled' => true], 'limits' => (object) [],
            'issued_at' => date(DATE_ATOM, $now), 'expires_at' => date(DATE_ATOM, $now + 300),
        ];
        $snapshot['signature_ed25519'] = base64_encode(sodium_crypto_sign_detached(
            'flexcrm:entitlement_snapshot:v1:'.$jcs->canonicalizeValue($snapshot), sodium_crypto_sign_secretkey($pair),
        ));
        sodium_memzero($pair);
        $redis = $this->app->make('redis')->connection('central');
        $redis->setex('ent:snap:v1:'.$account, 300, $jcs->canonicalizeValue($snapshot));
        $redis->setex('ent:epoch:v1:'.$account, 300, '3');
    }

    protected function tearDown(): void
    {
        if (is_file($this->keys.'/keys.json')) {
            unlink($this->keys.'/keys.json');
            rmdir($this->keys);
        }
        parent::tearDown();
    }
}
