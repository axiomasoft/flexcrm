<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OrgStructure\Presentation\Http\Requests;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

final class OrgProblem extends RuntimeException
{
    public function __construct(public readonly string $errorCode, public readonly int $status, public readonly bool $retryable = false)
    {
        parent::__construct($errorCode, $status);
    }

    public function render(Request $request): JsonResponse
    {
        $trace = $request->headers->get('traceparent', '');
        $title = Response::$statusTexts[$this->status] ?? 'Request failed';
        $headers = ['Content-Type' => 'application/problem+json'];
        if ($this->errorCode === 'command_in_progress') {
            $headers['Retry-After'] = '1';
        }

        return new JsonResponse([
            'type' => 'urn:flexcrm:error:'.$this->errorCode,
            'title' => $title,
            'status' => $this->status,
            'detail' => ucfirst(str_replace('_', ' ', $this->errorCode)).'.',
            'error_code' => $this->errorCode,
            'retryable' => $this->retryable,
            'trace_id' => preg_match('/\A00-([a-f0-9]{32})-[a-f0-9]{16}-[a-f0-9]{2}\z/', $trace, $matches) === 1
                ? $matches[1] : bin2hex(random_bytes(16)),
            ...($this->errorCode === 'command_in_progress' ? ['retry_after' => 1] : []),
        ], $this->status, $headers);
    }
}
