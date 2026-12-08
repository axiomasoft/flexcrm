<?php

declare(strict_types=1);

namespace FlexCrm\Tests\CrmCore\Feature\OrgStructure;

use DateTimeImmutable;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Wire\Client\WireDeadlineBudget;
use FlexChassis\Wire\Jcs\JcsDigest;
use FlexChassis\Wire\Server\WireCall;
use FlexChassis\Wire\Server\WireCommandStore;
use FlexChassis\Wire\Signing\WireContext;
use FlexChassis\Wire\Signing\WireHeaderConfig;
use FlexChassis\Wire\Tests\Support\WireFixture;
use FlexChassis\Wire\WireOperation;
use FlexCrm\Modules\Organization\Presentation\Http\Requests\OrgAccessProof;
use FlexCrm\Modules\Organization\Presentation\Http\Requests\OrgCommand;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\Group;
use Tenant\Data\Context\Selection;

require_once __DIR__.'/OrgRestApiTest.php';

#[Group('pg-integration')]
final class ApiPaginationEtagTokenAndSearchTest extends OrgHttpPostgresTestCase
{
    public function test_http_keyset_pagination_keeps_ties_in_order_and_rejects_bad_input(): void
    {
        $queries = [];
        $this->app['events']->listen(QueryExecuted::class, static function (QueryExecuted $query) use (&$queries): void {
            if ($query->connectionName === 'tenant') {
                $queries[] = $query->sql;
            }
        });
        $users = [self::ACTOR, $this->member];
        sort($users);
        foreach (['users' => $users, 'departments' => $this->departments] as $collection => $ids) {
            $path = '/api/v1/org/'.$collection;
            $first = self::json($this->request('GET', $path.'?limit=1'), 200);
            self::assertTrue($first['meta']['has_more']);
            $second = self::json($this->request('GET', $path.'?limit=1&cursor='.rawurlencode($first['meta']['next_cursor'])), 200);
            self::assertSame($ids, array_column([...$first['data'], ...$second['data']], 'id'));
            self::assertFalse($second['meta']['has_more']);
            self::assertNull($second['meta']['next_cursor']);
            $reverse = self::json($this->request('GET', $path.'?limit=1&cursor='.rawurlencode($second['meta']['prev_cursor'])), 200);
            self::assertSame($first['data'], $reverse['data']);
            self::assertSame('invalid_cursor', self::json($this->request('GET', $path.'?cursor=%25%3D'), 400)['error_code']);
            self::assertSame('validation_failed', self::json($this->request('GET', $path.'?limit=101'), 422)['error_code']);
        }
        self::assertNotEmpty($queries);
        foreach ($queries as $query) {
            self::assertDoesNotMatchRegularExpression('/\boffset\b/i', $query);
        }
    }

    public function test_etag_precondition_is_enforced_and_advances_on_patch(): void
    {
        foreach (['/api/v1/org/companies/'.self::COMPANY => ['name' => 'New Company'],
            '/api/v1/org/departments/'.$this->departments[0] => ['name' => 'New Department'],
            '/api/v1/org/settings' => ['locale' => 'en']] as $path => $data) {
            $get = $this->request('GET', $path);
            self::json($get, 200);
            $etag = $get->headers->get('ETag');
            self::assertMatchesRegularExpression('/^"v[0-9]+-[0-9a-f]{8}"$/', $etag);
            $key = ['Idempotency-Key' => 'patch-'.substr(hash('sha256', $path), 0, 12)];
            self::assertSame('precondition_required', self::json($this->request('PATCH', $path, $data, $key), 428)['error_code']);
            self::assertSame('precondition_failed', self::json($this->request('PATCH', $path, $data, $key + ['If-Match' => '"v0-00000000"']), 412)['error_code']);
            $changed = $this->request('PATCH', $path, $data, $key + ['If-Match' => $etag]);
            self::assertSame($data, array_intersect_key(self::json($changed, 200), $data));
            self::assertNotSame($etag, $changed->headers->get('ETag'));
            self::assertSame($changed->headers->get('ETag'), $this->request('GET', $path)->headers->get('ETag'));
        }
    }

    public function test_idempotency_replays_identical_commands_and_rejects_drift_and_advisory_lock_contention(): void
    {
        $path = '/api/v1/org/departments';
        $key = ['Idempotency-Key' => 'department-command'];
        $input = ['name' => 'Operations Extension', 'sort_order' => 12];
        $first = self::json($this->request('POST', $path, $input, $key), 201);
        $replayed = $this->request('POST', $path, array_reverse($input, true), $key);
        self::assertSame($first, self::json($replayed, 201));
        self::assertSame('true', $replayed->headers->get('FlexCrm-Idempotency-Replayed'));
        self::assertSame('idempotency_key_conflict',
            self::json($this->request('POST', $path, ['name' => 'Different'], $key), 409)['error_code']);

        $otherSession = $this->runtimePdo();
        $otherSession->beginTransaction();
        try {
            $context = WireContext::fromClaims(WireFixture::claims(), new WireHeaderConfig('FlexCrm', 'crm', ['central', 'crm', 'files', 'messenger', 'feed', 'ai'], 'central'));
            $call = new WireCall(new WireOperation('org.departments.store', 'POST', '/internal/v1/org/rest-command'),
                UuidV7::generate(), hash('sha256', 'spa:'.self::ACTOR.':'.self::ACTOR.':busy'), $context,
                JcsDigest::ofCanonical('{}'), 2000, WireDeadlineBudget::start(2000), '', '', '{}');
            $lockKey = (new WireCommandStore('org', OrgCommand::TABLE, false))->lockKey($call);
            $lock = $otherSession->prepare('SELECT pg_catalog.pg_try_advisory_xact_lock(pg_catalog.hashtextextended(?, 6051))');
            $lock->execute([$lockKey]);
            self::assertTrue($lock->fetchColumn());
            $busy = $this->request('POST', $path, ['name' => 'Busy'], ['Idempotency-Key' => 'busy']);
            self::assertSame('command_in_progress', self::json($busy, 409)['error_code']);
            self::assertSame('1', $busy->headers->get('Retry-After'));
        } finally {
            $otherSession->rollBack();
        }
        $overQuota = $this->request('POST', $path, ['name' => 'Over limit'], ['Idempotency-Key' => 'quota']);
        self::assertSame('quota_exceeded', self::json($overQuota, 402)['error_code']);
        self::assertSame(1, $this->admin->table('org.org_departments')->where('name', 'Operations Extension')->count());
    }

    public function test_stale_tenant_policy_stops_the_command_before_writing(): void
    {
        $this->admin->table('org.org_entitlement_cache')->update(['policy_epoch' => 2]);
        $response = $this->request('POST', '/api/v1/org/departments', ['name' => 'Stale write'], ['Idempotency-Key' => 'stale-policy']);
        self::assertSame('authorization_changed', self::json($response, 409)['error_code']);
        self::assertFalse($this->admin->table('org.org_departments')->where('name', 'Stale write')->exists());
    }

    public function test_pat_lifecycle_checks_role_hides_secret_and_revokes_admission(): void
    {
        $tokenId = UuidV7::generate();
        $secret = 'flx_pat_'.bin2hex(random_bytes(32));
        $tokens = [];
        $this->controlPlane(static function (string $operation, WireCall $call) use ($secret, $tokenId, &$tokens): array {
            $input = $call->payload();
            self::assertSame(self::ACCOUNT, $input->account_id);
            if ($operation === 'issue-token') {
                self::assertSame(self::COMPANY, $input->company_id);
                self::assertSame(self::ROLE, $input->active_role_id);
                self::assertSame(['org.company.view'], $input->abilities);
                self::assertSame(3600, $input->ttl_seconds);
                $tokens[$tokenId] = [
                    'token_id' => $tokenId, 'account_id' => self::ACCOUNT, 'company_id' => self::COMPANY,
                    'active_role_id' => self::ROLE, 'name' => $input->name, 'abilities' => $input->abilities,
                    'principal_type' => 'api_key', 'expires_at' => (new DateTimeImmutable('+1 hour'))->format(DATE_ATOM),
                    'digest' => hash('sha256', $secret),
                ];

                return $tokens[$tokenId] + ['token' => $secret];
            }
            if ($operation === 'revoke-token') {
                self::assertSame($tokenId, $input->token_id);
                unset($tokens[$tokenId]);

                return ['token_id' => $tokenId];
            }
            self::assertSame('list-tokens', $operation);

            return ['tokens' => array_values($tokens)];
        });
        // Use the authority fixture only at the host admission seam. Routes and authorization still run normally.
        $this->app->instance('crm.tenancy.http_admission', static function (Request $request) use (&$tokens, $tokenId): Selection {
            $bearer = $request->bearerToken();
            if ($bearer !== null && (!isset($tokens[$tokenId]) || !hash_equals($tokens[$tokenId]['digest'], hash('sha256', $bearer)))) {
                $request->attributes->remove(OrgAccessProof::class);
            }

            return $request->attributes->get(Selection::class);
        });

        $url = '/api/v1/auth/tokens';
        $key = ['Idempotency-Key' => 'mint-pat'];
        foreach ([['*', 422], ['ai.*', 422], ['org.member.edit.all', 403]] as [$ability, $status]) {
            self::json($this->request('POST', $url, ['name' => 'Denied', 'abilities' => [$ability]], $key), $status);
        }
        $input = ['name' => 'Integration', 'abilities' => ['org.company.view'], 'ttl_seconds' => 3600];
        $created = self::json($this->request('POST', $url, $input, $key), 201);
        self::assertSame($secret, $created['plain_text_token']);
        self::assertSame($tokenId, $created['id']);
        self::assertSame(self::ROLE, $created['active_role_id']);
        self::assertArrayNotHasKey('plain_text_token', self::json($this->request('POST', $url, $input, $key), 201));
        $listed = self::json($this->request('GET', $url), 200)['data'];
        self::assertSame([$tokenId], array_column($listed, 'id'));
        self::assertArrayNotHasKey('digest', $listed[0]);
        self::assertArrayNotHasKey('plain_text_token', $listed[0]);
        $bearer = ['Authorization' => 'Bearer '.$secret];
        self::assertSame('pat_cannot_mint_tokens', self::json($this->request('POST', $url, $input, $key + $bearer,
            principal: 'api_key', principalId: $tokenId), 403)['error_code']);
        self::json($this->request('GET', '/api/v1/org/companies', headers: $bearer, principal: 'api_key', principalId: $tokenId), 200);

        $cacheKey = 't:'.self::ACCOUNT.':pat:'.$tokenId.':state';
        $this->tenant(fn () => $this->app['cache']->store('tenant')->put($cacheKey, ['active' => true], 30));
        $this->tenant(fn () => self::assertSame(['active' => true], $this->app['cache']->store('tenant')->get($cacheKey)));
        self::assertSame(204, $this->request('DELETE', $url.'/'.$tokenId, headers: ['Idempotency-Key' => 'revoke-pat'])->getStatusCode());
        $this->tenant(fn () => self::assertNull($this->app['cache']->store('tenant')->get($cacheKey)));
        self::json($this->request('GET', '/api/v1/org/companies', headers: $bearer, principal: 'api_key', principalId: $tokenId), 401);
    }

    public function test_search_respects_company_rls_and_does_not_match_or_snippet_hidden_data(): void
    {
        $path = '/api/v1/search';
        $response = $this->request('GET', $path.'?q=Mercury&types=company,department,user');
        $results = self::json($response, 200)['data'];
        self::assertEqualsCanonicalizing(['company', 'department', 'user'], array_values(array_unique(array_column($results, 'type'))));
        self::assertNotContains($this->foreignCompany, array_column($results, 'id'));
        self::assertNotContains($this->foreignUser, array_column($results, 'id'));
        self::assertStringNotContainsString('Foreign', $response->getContent());
        self::assertStringNotContainsString('payrollsecret', $response->getContent());
        self::assertSame([], self::json($this->request('GET', $path.'?q=payrollsecret'), 200)['data']);
        self::assertSame('invalid_query_field', self::json($this->request('GET', $path.'?q=payrollsecret&field=salary'), 400)['error_code']);
    }
}
