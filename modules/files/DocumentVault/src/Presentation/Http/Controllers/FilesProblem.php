<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Presentation\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class FilesProblem
{
    /** @param array<string, string> $headers */
    public static function response(
        Request $request,
        string $code,
        int $status,
        bool $retryable = false,
        array $headers = [],
    ): JsonResponse {
        $traceparent = $request->headers->all('traceparent');
        $trace = count($traceparent) === 1
            && preg_match('/\A00-([0-9a-f]{32})-[0-9a-f]{16}-[0-9a-f]{2}\z/D', $traceparent[0], $parts) === 1
            && $parts[1] !== str_repeat('0', 32) ? $parts[1] : bin2hex(random_bytes(16));
        $title = Response::$statusTexts[$status] ?? 'Request failed';

        return new JsonResponse([
            'type' => 'urn:flexcrm:error:'.$code,
            'title' => $title,
            'status' => $status,
            'detail' => match ($code) {
                'legal_hold_active' => 'An active statutory retention hold blocks this operation.',
                'validation_failed' => 'One or more request parameters failed validation.',
                'wire_unavailable' => 'Verified Files Wire admission is unavailable.',
                default => $title.'.',
            },
            'error_code' => $code,
            'retryable' => $retryable,
            'trace_id' => $trace,
        ], $status, [
            'Content-Type' => 'application/problem+json',
            'Cache-Control' => 'private, no-store',
        ] + $headers);
    }
}
