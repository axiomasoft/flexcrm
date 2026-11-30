<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AccessControl\Presentation\Http;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class AccessProblemRenderer
{
    public static function render(Request $request, string $errorCode, int $status, bool $retryable = false): JsonResponse
    {
        $trace = $request->headers->get('traceparent', '');
        $title = Response::$statusTexts[$status] ?? 'Request failed';
        $headers = ['Content-Type' => 'application/problem+json'];
        if ($errorCode === 'command_in_progress') {
            $headers['Retry-After'] = '1';
        }

        return new JsonResponse([
            'type' => 'urn:flexcrm:error:'.$errorCode,
            'title' => $title,
            'status' => $status,
            'detail' => ucfirst(str_replace('_', ' ', $errorCode)).'.',
            'error_code' => $errorCode,
            'retryable' => $retryable,
            'trace_id' => preg_match('/\A00-([a-f0-9]{32})-[a-f0-9]{16}-[a-f0-9]{2}\z/', $trace, $matches) === 1
                ? $matches[1]
                : bin2hex(random_bytes(16)),
            ...($errorCode === 'command_in_progress' ? ['retry_after' => 1] : []),
        ], $status, $headers);
    }
}
