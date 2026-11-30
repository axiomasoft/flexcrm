<?php

declare(strict_types=1);

namespace FlexCrm\Modules\GlobalIdentity\Infrastructure;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

final class IdentityRateLimits
{
    public static function register(): void
    {
        RateLimiter::for('auth-login', static function (Request $request): array {
            $pending = $request->hasSession() && $request->routeIs('idp.challenge')
                ? $request->session()->get('idp.pending_mfa.email') : null;
            $email = $pending ?? $request->input('email');
            $email = is_string($email) ? mb_strtolower(trim(mb_substr($email, 0, 254, 'UTF-8')), 'UTF-8') : '';
            $ip = $request->ip() ?? 'unknown';

            return [self::limit(5, 'identity:'.$email.'|'.$ip), self::limit(20, 'ip:'.$ip)];
        });
        RateLimiter::for('api-read', static fn (Request $request): Limit => self::limit(300, self::actor($request)));
        RateLimiter::for('api-write', static fn (Request $request): Limit => self::limit(120, self::actor($request)));
        RateLimiter::for('webhook-in', static fn (Request $request): Limit => self::limit(600,
            $request->attributes->get('webhook.provider', 'unknown').':'.$request->attributes->get('webhook.binding_key', $request->ip())));
        RateLimiter::for('mcp-call', static fn (Request $request): Limit => self::limit(60,
            self::actor($request).':'.$request->attributes->get('idp.role', 'none')));
    }

    private static function actor(Request $request): string
    {
        return ($request->attributes->get('idp.account') ?? 'global').':'.$request->attributes->get('idp.actor', $request->ip());
    }

    private static function limit(int $max, string $key): Limit
    {
        return Limit::perMinute($max)->by($key)->response(static fn (Request $request, array $headers) => response()->json([
            'type' => 'urn:flexcrm:error:rate_limit_exceeded',
            'title' => 'Rate limit exceeded',
            'status' => 429,
            'error_code' => 'rate_limit_exceeded',
        ], 429, ['Content-Type' => 'application/problem+json', 'Cache-Control' => 'no-store'] + $headers));
    }
}
