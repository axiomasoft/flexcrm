<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Presentation\Http\Controllers;

use Closure;
use FlexCrm\Modules\Sales\Infrastructure\Consent\EncryptedUnsubscribeTokens;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Tenant\Exceptions\Context\ContextDenied;
use Tenant\Exceptions\Context\ContextUnavailable;

final class UnsubscribeAdmission
{
    public function handle(Request $request, Closure $next): Response
    {
        if (!preg_match('~\A'.EncryptedUnsubscribeTokens::PATH.'('.EncryptedUnsubscribeTokens::TOKEN_PATTERN.')\z~',
            $request->getPathInfo(), $parts)) {
            return $next($request);
        }
        if (!$request->isMethod('POST')) {
            return new Response(status: 405, headers: ['Allow' => 'POST', 'Cache-Control' => 'no-store']);
        }
        try {
            $selection = app(EncryptedUnsubscribeTokens::class)->admit($parts[1]);
        } catch (ContextDenied) {
            $selection = null;
        } catch (ContextUnavailable) {
            return self::problem(503, 'tenant_binding_unavailable', 'The unsubscribe service is temporarily unavailable.');
        }
        if ($selection === null) {
            return self::problem(403, 'authorization_denied', 'The unsubscribe token is unavailable.');
        }
        $request->attributes->set(self::class, $selection);

        return $next($request);
    }

    private static function problem(int $status, string $code, string $detail): JsonResponse
    {
        return new JsonResponse([
            'type' => 'urn:flexcrm:error:'.$code, 'title' => Response::$statusTexts[$status],
            'detail' => $detail, 'status' => $status, 'error_code' => $code, 'retryable' => $status === 503,
            'trace_id' => bin2hex(random_bytes(16)),
        ], $status, ['Content-Type' => 'application/problem+json', 'Cache-Control' => 'no-store']);
    }
}
