<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Infrastructure\ModelTransports;

use FlexCrm\Modules\AgentRuntime\Contracts\RuntimeFailure;

final readonly class OpenAiCompatibleTransport
{
    public function __construct(private ModelHttp $http, private ProviderEndpoint $endpoint) {}

    /** @param array<string, mixed> $payload @return array<string, mixed> */
    public function generate(string $operation, #[\SensitiveParameter] array $payload, string $intent, string $traceparent, int $deadline): array
    {
        $path = match ($operation) {
            'chat' => '/v1/chat/completions',
            'responses' => '/v1/responses',
            default => throw new RuntimeFailure(400, 'invalid_model_operation'),
        };
        $payload['stream'] = false;

        $response = $this->send($path, json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'application/json', $intent, $traceparent, $deadline);

        return isset($response['job_id']) ? $this->completion($operation, (string) ($payload['model'] ?? ''), $response)
            : $response;
    }

    /** The document must already be qualified for local ingest by the caller. */
    public function analyze(string $extension, #[\SensitiveParameter] string $document, #[\SensitiveParameter] string $maskedInstructions,
        string $intent, string $traceparent, int $deadline): array
    {
        if (parse_url($this->endpoint->origin, PHP_URL_HOST) !== 'agent-hub') {
            throw new RuntimeFailure(403, 'model_ingest_requires_internal_agenthub');
        }
        if (!in_array($extension, ['xlsx', 'xls', 'xlsb', 'gge', 'xml', 'pdf'], true)
            || $document === '' || strlen($document) > 16_777_216 || strlen($maskedInstructions) > 1_048_576) {
            throw new RuntimeFailure(400, 'invalid_ingest_document');
        }
        $boundary = bin2hex(random_bytes(24));
        $body = "--{$boundary}\r\nContent-Disposition: form-data; name=\"execution_mode\"\r\n\r\nsync\r\n"
            ."--{$boundary}\r\nContent-Disposition: form-data; name=\"instructions\"\r\n\r\n{$maskedInstructions}\r\n"
            ."--{$boundary}\r\nContent-Disposition: form-data; name=\"files[]\"; filename=\"input.{$extension}\"\r\n"
            ."Content-Type: application/octet-stream\r\n\r\n{$document}\r\n--{$boundary}--\r\n";

        return $this->send('/v1/documents/analyze', $body, 'multipart/form-data; boundary='.$boundary, $intent, $traceparent, $deadline);
    }

    /** @return array<string, mixed> */
    private function send(string $path, #[\SensitiveParameter] string $body, string $contentType, string $intent, string $traceparent, int $deadline): array
    {
        $headers = $this->headers($intent, $traceparent);
        try {
            // Leave time for the status lookup within the same monotonic deadline.
            return $this->http->request('POST', $this->endpoint->origin.$path, $headers + ['Content-Type' => $contentType],
                $body, $deadline - 2_000_000_000);
        } catch (UncertainProviderResponse) {
            return $this->recover($intent, $headers, $deadline);
        }
    }

    /** Reconcile a persisted, uncertain effect.
     * @return array<string, mixed>
     */
    public function lookup(string $intent, string $traceparent, int $deadline): array
    {
        return $this->recover($intent, $this->headers($intent, $traceparent), $deadline);
    }

    /** @return array<string, string> */
    private function headers(string $intent, string $traceparent): array
    {
        if (!preg_match('/\A[A-Za-z0-9:_-]{1,128}\z/', $intent)) {
            throw new RuntimeFailure(400, 'invalid_model_intent');
        }
        return [
            'Authorization' => 'Bearer '.$this->endpoint->key(),
            'Idempotency-Key' => $intent,
            'traceparent' => ProviderEndpoint::traceparent($traceparent),
            'Accept' => 'application/json',
        ];
    }

    /** @param array<string, string> $headers @return array<string, mixed> */
    private function recover(string $intent, #[\SensitiveParameter] array $headers, int $deadline): array
    {
        $base = $this->endpoint->origin.'/v1/jobs/';
        $job = $this->http->request('GET', $base.'by-idempotency/'.rawurlencode($intent), $headers, null, $deadline);
        $id = $job['job_id'] ?? null;
        if (($job['status'] ?? null) !== 'COMPLETED' || !is_string($id)
            || !preg_match('/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/', $id)) {
            throw new UncertainProviderResponse('model_outcome_unknown');
        }
        $result = $this->http->request('GET', $base.$id.'/result', $headers, null, $deadline);
        if (($result['job_id'] ?? null) !== $id || ($result['status'] ?? null) !== 'COMPLETED') {
            throw new UncertainProviderResponse('model_outcome_unknown');
        }

        return $result;
    }

    /** Restore the completion envelope from the sidecar's model-independent result. */
    private function completion(string $operation, string $model, #[\SensitiveParameter] array $job): array
    {
        if (!array_key_exists('output', $job)) {
            throw new UncertainProviderResponse('model_outcome_unknown');
        }
        $output = $job['output'];
        $text = is_string($output) ? $output : json_encode($output, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $usage = $job['usage'] ?? [];
        if ($operation === 'responses') {
            return [
                'id' => 'resp_'.$job['job_id'], 'object' => 'response', 'model' => $model, 'status' => 'completed',
                'output' => [['type' => 'message', 'role' => 'assistant', 'status' => 'completed',
                    'content' => [['type' => 'output_text', 'text' => $text, 'annotations' => []]]]],
                'usage' => $usage,
            ];
        }

        return [
            'id' => 'chatcmpl-'.$job['job_id'], 'object' => 'chat.completion', 'model' => $model,
            'choices' => [['index' => 0, 'message' => ['role' => 'assistant', 'content' => $text], 'finish_reason' => 'stop']],
            'usage' => [
                'prompt_tokens' => $usage['input_tokens'] ?? null,
                'completion_tokens' => $usage['output_tokens'] ?? null,
                'prompt_tokens_details' => ['cached_tokens' => $usage['cached_read_tokens'] ?? 0],
            ],
        ];
    }
}
