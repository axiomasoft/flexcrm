<?php

declare(strict_types=1);

namespace FlexCrm\ControlPlane\Tests\Feature\GlobalIdentity;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexCrm\Modules\Identity\Contracts\PatAuthorization;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Identity\Domain\PatPolicy;
use FlexCrm\Modules\Identity\Domain\ResetToken;
use FlexCrm\Modules\Identity\Infrastructure\PasswordResetMail;
use FlexCrm\Modules\Identity\Infrastructure\PasswordResets;
use FlexCrm\Modules\Identity\Presentation\CrossSiteCallbackCookie;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Redis;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use PragmaRX\Google2FA\Google2FA;

require_once __DIR__.'/IdentityInvariantsH1H4Test.php';

final class SanctumFortifySecurityTest extends TestCase
{
    #[Group('identity-unit')]
    public function test_pat_policy_requires_non_wildcard_abilities_and_integral_bounded_ttl(): void
    {
        self::assertSame(86400, PatPolicy::ttl());
        self::assertSame(604800, PatPolicy::ttl(604800));
        self::assertSame(7776000, PatPolicy::ttl(7776000));
        self::assertSame(['identity.me', 'crm.deals.read'], PatPolicy::abilities(['identity.me', 'crm.deals.read']));
        foreach ([null, 0, -1, 86400.0, '86400', 7776001] as $invalid) {
            try {
                PatPolicy::ttl($invalid);
                self::fail('Invalid lifetime was accepted.');
            } catch (DomainProblem $error) {
                self::assertSame(422, $error->httpStatus());
            }
        }
        foreach ([['*'], ['ai.*'], [], ['name' => 'identity.me'], [null], [' identity.me']] as $invalid) {
            try {
                PatPolicy::abilities($invalid);
                self::fail('Invalid ability list was accepted.');
            } catch (DomainProblem $error) {
                self::assertSame(422, $error->httpStatus());
            }
        }
    }

    #[Group('identity-unit')]
    public function test_password_reset_tokens_are_signed_and_survive_key_rotation(): void
    {
        $previous = random_bytes(32);
        $current = random_bytes(32);
        $token = ResetToken::issue(UuidV7::generate(), $previous);
        self::assertLessThanOrEqual(120, strlen($token));
        self::assertTrue(ResetToken::authentic($token, [$current, $previous]));
        self::assertFalse(ResetToken::authentic($token, [$current]));
        $token[0] = $token[0] === 'a' ? 'b' : 'a';
        self::assertFalse(ResetToken::authentic($token, [$current, $previous]));
    }

    #[Group('identity-unit')]
    public function test_store_and_cookie_configuration_has_explicit_isolation(): void
    {
        $path = dirname(__DIR__, 3).'/config/';
        $cache = require $path.'cache.php';
        self::assertSame('tenant', $cache['default']);
        self::assertSame('central', $cache['limiter']);
        self::assertFalse($cache['serializable_classes']);
        foreach (['tenant' => ['redis-tenant', 't:'], 'central' => ['redis-central', 'cp:'],
            'flexcrm_session' => ['redis-session', 'sess:']] as $store => [$connection, $prefix]) {
            self::assertSame($connection, $cache['stores'][$store]['connection']);
            self::assertSame($prefix, $cache['stores'][$store]['prefix']);
        }
    }

    #[Group('identity-integration')]
    public function test_config_cached_spa_session_is_kept_only_in_db_two_and_csrf_is_required(): void
    {
        IdentityFeatureHarness::with(function (IdentityFeatureHarness $fixture): void {
            $identity = $fixture->identity();
            $alpha = $fixture->account($identity, 'alpha');
            $beta = $fixture->account($identity, 'beta');
            $invalid = $fixture->call('POST', '/api/v1/auth/login', [],
                ['Origin' => 'https://untrusted.example']);
            self::assertSame(403, $invalid->getStatusCode());
            self::assertSame(204, $fixture->call('GET', '/sanctum/csrf-cookie')->getStatusCode());
            $input = ['email' => IdentityFeatureHarness::EMAIL, 'password' => IdentityFeatureHarness::PASSWORD, 'device_name' => 'SPA test'];
            self::assertSame(419, $fixture->call('POST', '/api/v1/auth/login', $input, ['X-XSRF-TOKEN' => ''])->getStatusCode());
            $response = $fixture->call('POST', '/api/v1/auth/login', $input);
            self::assertSame(200, $response->getStatusCode(), $response->getContent());
            $session = array_values(array_filter($response->headers->getCookies(),
                static fn ($cookie): bool => $cookie->getName() === 'flexcrm_session'))[0];
            self::assertTrue($session->isHttpOnly());
            self::assertTrue($session->isSecure());
            self::assertSame('lax', $session->getSameSite());
            self::assertSame('1', ini_get('session.use_strict_mode'));

            $cipher = $fixture->app->make('encrypter');
            $prefixedSession = $cipher->decrypt($session->getValue(), false);
            $key = 'sess:'.substr($prefixedSession, 41);
            foreach (['redis-tenant' => 0, 'redis-central' => 1, 'redis-session' => 2] as $name => $index) {
                $connection = $fixture->app->make('redis')->connection($name);
                self::assertSame($index, $connection->client()->getDBNum());
                self::assertSame((int) ($index === 2), $connection->exists($key));
            }
            foreach ([$beta, $alpha] as $target) {
                $reply = $fixture->call('POST', '/api/v1/auth/switch-account', ['account_id' => $target['account']],
                    ['Idempotency-Key' => $target['account']]);
                self::assertSame(200, $reply->getStatusCode(), $reply->getContent());
                self::assertSame($target['account'], $fixture->body($reply)['account_id']);
            }
            $fixture->app->make('config')->set('database.redis.redis-central.port', 1);
            $fixture->app->forgetInstance('redis');
            Redis::clearResolvedInstance('redis');
            $outage = $fixture->call('GET', '/api/v1/auth/me');
            self::assertSame(503, $outage->getStatusCode());
            self::assertArrayNotHasKey('flexcrm_session', $fixture->cookies);
        }, cached: true);
    }

    #[Group('identity-integration')]
    public function test_pat_scope_expiry_default_and_revocation(): void
    {
        IdentityFeatureHarness::with(function (IdentityFeatureHarness $fixture): void {
            $identity = $fixture->identity();
            $account = $fixture->account($identity, 'alpha');
            $role = UuidV7::generate();
            $fixture->login();
            $fixture->app->instance(PatAuthorization::class, $this->createMock(PatAuthorization::class));
            self::assertSame(129600, config('sanctum.expiration'));
            $issued = Carbon::parse('now');
            Carbon::setTestNow($issued);
            $input = ['company_id' => $account['company'], 'active_role_id' => $role, 'name' => 'test PAT', 'abilities' => ['identity.me']];

            foreach (['*', 'ai.*'] as $ability) {
                $response = $fixture->call('POST', '/api/v1/auth/tokens', ['abilities' => [$ability]] + $input, ['Idempotency-Key' => 'wildcard']);
                self::assertSame(422, $response->getStatusCode());
            }
            $wire = $fixture->wire('issue-token', $account, $identity, $role,
                ['account_id' => $account['account'], 'ttl_seconds' => 604800] + $input, 'seven-days');
            self::assertSame(200, $wire->getStatusCode(), $wire->getContent());
            $seven = $fixture->body($wire)['data'];
            $replay = $fixture->wire('issue-token', $account, $identity, $role,
                ['account_id' => $account['account'], 'ttl_seconds' => 604800] + $input, 'seven-days');
            self::assertArrayNotHasKey('token', $fixture->body($replay)['data']);
            $default = $fixture->call('POST', '/api/v1/auth/tokens', $input, ['Idempotency-Key' => 'default']);
            self::assertSame(201, $default->getStatusCode());
            $short = $fixture->body($default);
            self::assertSame(86400, strtotime($short['expires_at']) - $issued->timestamp);
            self::assertSame(604800, strtotime($seven['expires_at']) - $issued->timestamp);
            $row = $fixture->db->table('identity.cp_identities_pat')->where('id', $seven['token_id'])->first();
            self::assertSame(hash('sha256', $seven['token']), $row->token);
            self::assertSame($account['account'], $row->account_id);
            self::assertSame($account['company'], $row->company_id);
            self::assertSame($role, $row->active_role_id);
            self::assertSame('api_key', $row->principal_type);
            self::assertSame(['identity.me'], json_decode($row->abilities, true, flags: JSON_THROW_ON_ERROR));

            $sevenHeaders = ['Authorization' => 'Bearer '.$seven['token']];
            $shortHeaders = ['Authorization' => 'Bearer '.$short['token']];
            $roleSwitch = $fixture->call('POST', '/api/v1/auth/switch-role', headers: $sevenHeaders, spa: false);
            self::assertSame(403, $roleSwitch->getStatusCode());
            $problem = $fixture->body($roleSwitch);
            self::assertSame('identity.role_switch_forbidden_for_api_key', $problem['error_code']);
            self::assertSame('role_switch_forbidden_for_api_key', $problem['legacy_error_code']);
            Carbon::setTestNow($issued->copy()->addHours(25));
            self::assertSame(200, $fixture->call('GET', '/api/v1/auth/me', headers: $sevenHeaders, spa: false)->getStatusCode());
            self::assertSame(401, $fixture->call('GET', '/api/v1/auth/me', headers: $shortHeaders, spa: false)->getStatusCode());
            Carbon::setTestNow($issued->copy()->addDays(7)->addSecond());
            self::assertSame(401, $fixture->call('GET', '/api/v1/auth/me', headers: $sevenHeaders, spa: false)->getStatusCode());

            Carbon::setTestNow($issued->copy()->addHours(25));
            $reply = $fixture->wire('revoke-token', $account, $identity, $role,
                ['account_id' => $account['account'], 'token_id' => $seven['token_id']], 'revoke-seven-days');
            self::assertSame(200, $reply->getStatusCode(), $reply->getContent());
            self::assertSame(401, $fixture->call('GET', '/api/v1/auth/me', headers: $sevenHeaders, spa: false)->getStatusCode());
        });
    }

    #[Group('identity-integration')]
    public function test_fortify_totp_recovery_and_password_reset_do_not_enumerate(): void
    {
        IdentityFeatureHarness::with(function (IdentityFeatureHarness $fixture): void {
            $identity = $fixture->identity();
            $fixture->login();
            $uri = '/api/v1/auth/two-factor';
            self::assertSame(403, $fixture->call('POST', $uri, ['password' => 'incorrect'])->getStatusCode());
            $enroll = $fixture->call('POST', $uri, ['password' => IdentityFeatureHarness::PASSWORD]);
            parse_str((string) parse_url($fixture->body($enroll)['otpauth_url'], PHP_URL_QUERY), $parts);
            $code = $fixture->app->make(Google2FA::class)->getCurrentOtp($parts['secret']);
            $invalid = $code === '000000' ? '111111' : '000000';
            self::assertSame(422, $fixture->call('POST', $uri, ['password' => IdentityFeatureHarness::PASSWORD, 'code' => $invalid])->getStatusCode());
            $response = $fixture->call('POST', $uri, ['password' => IdentityFeatureHarness::PASSWORD, 'code' => $code]);
            self::assertSame(200, $response->getStatusCode(), $response->getContent());
            $recovery = $fixture->body($response)['recovery_codes'][0];
            $hashes = $fixture->db->table('identity.cp_identities')->where('id', $identity)->value('mfa_recovery_hashes');
            self::assertStringNotContainsString($recovery, $hashes);
            self::assertStringContainsString(hash('sha256', $recovery), $hashes);

            self::assertSame(204, $fixture->call('POST', '/api/v1/auth/logout')->getStatusCode());
            self::assertArrayNotHasKey('flexcrm_session', $fixture->cookies);
            self::assertSame(['two_factor' => true], $fixture->login());
            $challenge = $fixture->call('POST', '/api/v1/auth/two-factor-challenge', ['recovery_code' => $recovery]);
            self::assertSame(200, $challenge->getStatusCode());
            self::assertSame(204, $fixture->call('POST', '/api/v1/auth/logout')->getStatusCode());
            self::assertSame(['two_factor' => true], $fixture->login());
            self::assertSame(422, $fixture->call('POST', '/api/v1/auth/two-factor-challenge', ['recovery_code' => $recovery])->getStatusCode());

            Notification::fake();
            $fixture->rotateClientIp();
            $known = $fixture->call('POST', '/api/v1/auth/forgot-password', ['email' => IdentityFeatureHarness::EMAIL], spa: false);
            $unknown = $fixture->call('POST', '/api/v1/auth/forgot-password', ['email' => 'unknown@example.test'], spa: false);
            self::assertSame(200, $known->getStatusCode());
            self::assertSame($known->getContent(), $unknown->getContent());
            self::assertSame($known->headers->all(), $unknown->headers->all());
            $resets = $fixture->app->make(PasswordResets::class);
            self::assertTrue($resets->deliverNext());
            self::assertTrue($resets->deliverNext());
            self::assertFalse($resets->deliverNext());
            $landing = null;
            Notification::assertSentOnDemand(PasswordResetMail::class, static function ($notification, $channels, $recipient) use (&$landing): bool {
                self::assertSame(IdentityFeatureHarness::EMAIL, $recipient->routes['mail']);
                $landing = $notification->toMail($recipient)->actionUrl;

                return true;
            });
            self::assertStringStartsWith(config('auth_idp.password_reset_url').'?token=', $landing);
            parse_str((string) parse_url($landing, PHP_URL_QUERY), $params);
            $newPassword = 'An alternate long password';
            $reset = $fixture->call('POST', '/api/v1/auth/reset-password',
                $params + ['password' => $newPassword, 'password_confirmation' => $newPassword], spa: false);
            self::assertSame(200, $reset->getStatusCode(), $reset->getContent());
            self::assertSame(2, $fixture->db->table('identity.cp_identities')->where('id', $identity)->value('global_revocation_epoch'));

            $callback = Request::create('https://id.flex1.ru/saml/acs', 'POST');
            $callback->setRouteResolver(static fn () => (new Route('POST', 'saml/acs', []))->name('saml.acs'));
            $cookie = CrossSiteCallbackCookie::create($callback, 'opaque');
            self::assertTrue($cookie->isSecure());
            self::assertSame('none', $cookie->getSameSite());
            self::assertSame('/saml/acs', $cookie->getPath());
        });
    }

    #[Group('identity-integration')]
    public function test_named_rate_limits_return_rfc9457_and_retry_headers(): void
    {
        IdentityFeatureHarness::with(function (IdentityFeatureHarness $fixture): void {
            $limits = ['auth-login' => 5, 'api-read' => 300, 'api-write' => 120, 'webhook-in' => 600, 'mcp-call' => 60];
            $router = $fixture->app->make('router');
            foreach ($limits as $name => $attempts) {
                $path = '/p22-test/quota/'.$name;
                $router->get($path, static fn () => response()->noContent())->middleware('throttle:'.$name);
                $response = null;
                for ($attempt = 0; $attempt <= $attempts; ++$attempt) {
                    $response = $fixture->call('GET', $path, ['email' => 'rate-limit@example.test'], spa: false);
                    self::assertSame($attempt === $attempts ? 429 : 204, $response->getStatusCode(), $name);
                }
                self::assertSame('application/problem+json', $response->headers->get('Content-Type'));
                self::assertSame('rate_limit_exceeded', $fixture->body($response)['error_code']);
                self::assertSame((string) $attempts, $response->headers->get('X-RateLimit-Limit'));
                self::assertSame('0', $response->headers->get('X-RateLimit-Remaining'));
                self::assertTrue($response->headers->has('Retry-After'));
                self::assertTrue($response->headers->has('X-RateLimit-Reset'));
            }
        });
    }
}
