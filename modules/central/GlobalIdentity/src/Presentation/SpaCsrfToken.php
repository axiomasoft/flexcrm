<?php

declare(strict_types=1);

namespace FlexCrm\Modules\GlobalIdentity\Presentation;

use Closure;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Cookie\CookieValuePrefix;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Session\TokenMismatchException;

final class SpaCsrfToken extends PreventRequestForgery
{
    public function handle($request, Closure $next)
    {
        if (!$this->isReading($request) && !$this->tokensMatch($request)) {
            throw new TokenMismatchException('CSRF token mismatch.');
        }

        return $this->addCookieToResponse($request, $next($request));
    }

    protected function getTokenFromRequest($request)
    {
        $header = $request->header('X-XSRF-TOKEN');
        if (!is_string($header) || $header === '') {
            return null;
        }
        try {
            return CookieValuePrefix::remove($this->encrypter->decrypt($header, static::serialized()));
        } catch (DecryptException) {
            return null;
        }
    }
}
