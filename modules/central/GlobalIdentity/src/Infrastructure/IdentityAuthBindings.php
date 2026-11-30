<?php

declare(strict_types=1);

namespace FlexCrm\Modules\GlobalIdentity\Infrastructure;

use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Laravel\Fortify\TwoFactorAuthenticationProvider as FortifyTotp;
use Laravel\Sanctum\Sanctum;
use PragmaRX\Google2FA\Google2FA;
use RuntimeException;

final class IdentityAuthBindings
{
    public static function configure(Application $app): void
    {
        $config = $app->make('config');
        foreach (['tenant' => ['cache', 0], 'central' => ['central', 1], 'session' => ['session', 2]] as $name => [$source, $index]) {
            $config->set('database.redis.redis-'.$name, array_replace(
                $config->get('database.redis.'.$source, []),
                ['database' => $index, 'prefix' => '', 'timeout' => 1.0, 'read_timeout' => 1.0],
            ));
        }
        $config->set([
            'session.connection' => 'redis-session',
            'session.store' => 'flexcrm_session',
            'tenant.cache_stores' => ['tenant'],
            'tenant.central_cache_stores' => ['central'],
            'tenant.facilities.session' => false,
            'tenant.shared.session' => [
                'owner' => 'flexcrm:central-idp', 'purpose' => 'Cross-account IdP session custody',
            ],
            'auth.guards.web' => ['driver' => 'session', 'provider' => 'identities'],
            'auth.providers.identities' => ['driver' => 'eloquent', 'model' => Identity::class],
            'fortify-options.two-factor-authentication' => ['confirm' => true, 'confirmPassword' => true],
        ]);
        if (interface_exists(TwoFactorAuthenticationProvider::class)
            && class_exists(FortifyTotp::class)
            && class_exists(Google2FA::class)) {
            $app->singleton(TwoFactorAuthenticationProvider::class, static fn (Application $c) => new FortifyTotp($c->make(Google2FA::class)));
        }
    }

    public static function boot(): void
    {
        ini_set('session.use_strict_mode', '1');
        if (ini_get('session.use_strict_mode') !== '1') {
            throw new RuntimeException('The IdP requires strict PHP sessions.');
        }
        if (class_exists(Sanctum::class)) {
            Sanctum::usePersonalAccessTokenModel(FlexCrmPersonalAccessToken::class);
            Sanctum::getAccessTokenFromRequestUsing(static function (Request $request): ?string {
                return $request->hasHeader('Origin') || $request->hasHeader('Sec-Fetch-Site') || $request->hasSession()
                    ? null : $request->bearerToken();
            });
            Sanctum::authenticateAccessTokensUsing(static fn (FlexCrmPersonalAccessToken $token, bool $valid): bool =>
                app(PersonalAccessTokens::class)->valid($token, $valid));
        }
        $url = (string) config('auth_idp.password_reset_url');
        if (filter_var($url, FILTER_VALIDATE_URL) === false || parse_url($url, PHP_URL_SCHEME) !== 'https'
            || array_intersect(['user', 'pass', 'query', 'fragment'], array_keys(parse_url($url))) !== []) {
            throw new RuntimeException('The IdP reset landing URL must be a trusted HTTPS URL.');
        }
        if (class_exists(ResetPassword::class)) {
            ResetPassword::createUrlUsing(static fn (object $user, string $token): string => $url.'?'.http_build_query([
                'token' => $token, 'email' => $user->getEmailForPasswordReset(),
            ], '', '&', PHP_QUERY_RFC3986));
        }
    }

    public static function clearSession(Request $request): void
    {
        if (!$request->hasSession()) {
            return;
        }
        $request->attributes->set('idp.clear_session_cookie', true);
        try {
            Auth::guard('web')->forgetUser();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        } catch (\Throwable) {
            $request->session()->flush();
        }
    }
}
