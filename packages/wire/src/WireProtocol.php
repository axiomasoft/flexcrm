<?php

declare(strict_types=1);

namespace FlexChassis\Wire;

use FlexChassis\Wire\Client\WireDeadlineBudget;
use FlexChassis\Wire\Client\WireReceipt;
use FlexChassis\Wire\Jcs\DuplicateJsonKeyException;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexChassis\Wire\Jcs\JcsDigest;
use FlexChassis\Wire\Server\WireCall;
use FlexChassis\Wire\Signing\KeyRingInterface;
use FlexChassis\Wire\Signing\WireContext;
use FlexChassis\Wire\Signing\WireContextHeader;
use FlexChassis\Wire\Signing\WireHeaderConfig;
use FlexChassis\Wire\Signing\WireSignatureVerifier;
use FlexChassis\Wire\Signing\WireSigner;
use Closure;
use InvalidArgumentException;
use JsonException;
use stdClass;

final readonly class WireProtocol
{
    private JcsCanonicalizer $jcs;
    private WireContextHeader $contextHeader;
    private WireSigner $signer;
    private WireSignatureVerifier $verifier;
    /** @var Closure(): int */
    private Closure $unixMs;
    /** @var Closure(): int */
    private Closure $nowNs;

    /**
     * @param (Closure(): int)|null $unixMs
     * @param (Closure(): int)|null $nowNs
     */
    public function __construct(
        public WireHeaderConfig $headers,
        KeyRingInterface $keys,
        ?Closure $unixMs = null,
        ?Closure $nowNs = null,
    ) {
        $this->jcs = new JcsCanonicalizer();
        $this->contextHeader = new WireContextHeader($headers, $this->jcs);
        $this->signer = new WireSigner($keys);
        $this->verifier = new WireSignatureVerifier($keys);
        $this->unixMs = $unixMs ?? static fn (): int => (int) floor(microtime(true) * 1000);
        $this->nowNs = $nowNs ?? static fn (): int => (int) hrtime(true);
    }

    /** @param int|Closure(): int $deadlineMs */
    public function request(
        WireOperation $operation,
        WireContext $context,
        string $operationId,
        ?string $idempotencyKey,
        string $json,
        int|Closure $deadlineMs,
        string $traceparent,
        ?WireCall $parent = null,
    ): WireRequest {
        $context = WireContext::fromClaims(array_replace($context->claims(), [
            'issued_at_unix_ms' => ($this->unixMs)(),
            'nonce' => bin2hex(random_bytes(16)),
            'hop_count' => $parent === null ? $context->hopCount : $parent->context->hopCount + 1,
        ]), $this->headers, $operation->accountLevel);
        if ($context->issuerCell !== $this->headers->localCell) {
            throw new InvalidArgumentException('Wire issuer must match the configured local cell.');
        }

        $this->validateIdentity($operation, $operationId, $idempotencyKey, $traceparent);
        [$canonical, $digest] = $this->inspectPayload($json);
        $rawContext = $this->contextHeader->encode($context);
        $deadlineMs = $deadlineMs instanceof Closure ? $deadlineMs() : $deadlineMs;
        self::parseDeadline((string) $deadlineMs);

        $signature = $this->signer->sign($context->issuerCell, self::requestSigningString(
            $operation, $rawContext, $idempotencyKey, $digest, $deadlineMs,
        ));
        // The route binds the operation name. The operation ID is receipt correlation metadata.
        $headers = [
            $this->headers->context() => $rawContext,
            $this->headers->signature() => $signature,
            $this->headers->operationId() => $operationId,
            $this->headers->deadline() => (string) $deadlineMs,
            $this->headers->digest() => $digest->value,
            'Traceparent' => $traceparent,
            'Content-Type' => 'application/json',
        ];
        if ($idempotencyKey !== null) {
            $headers['Idempotency-Key'] = $idempotencyKey;
        }

        return new WireRequest($operation->method, $operation->path, $headers, $canonical);
    }

    public function verifyRequest(WireRequest $request, WireOperation $operation): WireCall
    {
        $startedAt = ($this->nowNs)();
        if ($request->method !== $operation->method || $request->path !== $operation->path) {
            throw new WireError('invalid_route', 400, 'Wire request does not match the registered operation.');
        }

        $signature = $request->header($this->headers->signature()) ?? '';
        if ($signature === '') {
            throw new WireError('invalid_signature', 401, 'Missing Wire signature.');
        }
        $rawContext = $request->header($this->headers->context()) ?? '';
        $context = $this->contextHeader->decode($rawContext, $operation->accountLevel);
        $deadlineMs = self::parseDeadline($request->header($this->headers->deadline()));
        $operationId = $request->header($this->headers->operationId()) ?? '';
        $idempotencyKey = $request->header('Idempotency-Key');
        $traceparent = $request->header('Traceparent') ?? '';
        $this->validateIdentity($operation, $operationId, $idempotencyKey, $traceparent);

        try {
            $claimedDigest = new JcsDigest($request->header($this->headers->digest()) ?? '');
        } catch (InvalidArgumentException) {
            throw new WireError('invalid_digest', 400, 'Invalid or missing Wire content digest.');
        }
        $this->verifier->verify($context->issuerCell, $signature, self::requestSigningString(
            $operation, $rawContext, $idempotencyKey, $claimedDigest, $deadlineMs,
        ));
        $this->verifier->verifyContext($context, $this->headers->localCell, ($this->unixMs)());
        WireDeadlineBudget::admitInbound($deadlineMs);

        [$canonical, $digest] = $this->inspectPayload($request->body);
        if (!$claimedDigest->equals($digest)) {
            throw new WireError('content_digest_mismatch', 400, 'Wire payload does not match its signed digest.');
        }

        return new WireCall(
            $operation,
            $operationId,
            $idempotencyKey,
            $context,
            $digest,
            $deadlineMs,
            WireDeadlineBudget::start($deadlineMs, $this->nowNs, $startedAt),
            $traceparent,
            $signature,
            $canonical,
        );
    }

    public function response(WireCall $call, WireResult $result): WireResponse
    {
        $envelope = [
            'envelope_kind' => 'response',
            'operation_id' => $call->operationId,
            'input_hash' => $call->inputHash->value,
            'deadline_remaining_ms' => $call->deadline->remainingMs(),
            'traceparent' => $call->traceparent,
            'outcome' => $result->outcome->value,
            'replayed' => $result->replayed,
            'revision' => $result->revision,
            'data' => $result->data,
            'problem' => $result->problem,
        ];
        $signature = $this->signer->sign($this->headers->localCell, $this->responseSigningString(
            $call->signatureHmacSha256, $result->status, $envelope,
        ));
        $envelope['signature_hmac_sha256'] = $signature;
        $headers = [
            'Content-Type' => 'application/json',
            'Cache-Control' => 'no-store',
            $this->headers->signature() => $signature,
            $this->headers->replayed() => $result->replayed ? 'true' : 'false',
        ];
        $retryAfter = $result->problem->retry_after ?? null;
        if (is_int($retryAfter)) {
            $headers['Retry-After'] = (string) $retryAfter;
        }

        return new WireResponse($result->status, $headers, json_encode($envelope, JSON_THROW_ON_ERROR));
    }

    public function verifyResponse(WireRequest $request, string $remoteCell, WireResponse $response): WireReceipt
    {
        $signature = $request->header($this->headers->signature()) ?? '';
        $operationId = $request->header($this->headers->operationId()) ?? '';
        $trace = $request->header('Traceparent');
        $hash = new JcsDigest($request->header($this->headers->digest()) ?? '');

        try {
            $canonical = $this->jcs->canonicalize($response->body, true);
            $envelope = json_decode($canonical, flags: JSON_THROW_ON_ERROR);
            if (!$envelope instanceof stdClass || !is_string($envelope->signature_hmac_sha256 ?? null)) {
                throw new InvalidArgumentException('Missing signed response envelope.');
            }

            $responseSignature = $envelope->signature_hmac_sha256;
            $signedFields = get_object_vars($envelope);
            unset($signedFields['signature_hmac_sha256']);
            $this->verifier->verify($remoteCell, $responseSignature, $this->responseSigningString(
                $signature, $response->status, $signedFields,
            ));

            $supportedFields = [
                'envelope_kind', 'operation_id', 'input_hash', 'deadline_remaining_ms', 'traceparent',
                'outcome', 'replayed', 'revision', 'context', 'data', 'problem',
            ];
            if (array_diff(array_keys($signedFields), $supportedFields) !== []) {
                throw new InvalidArgumentException('Unexpected Wire response field.');
            }
            if (array_key_exists('context', $signedFields)) {
                $this->verifyResponseContext($signedFields['context'], $remoteCell);
            }

            $outcome = is_string($envelope->outcome ?? null) ? WireOutcome::tryFrom($envelope->outcome) : null;
            $remaining = $envelope->deadline_remaining_ms ?? null;
            $data = $envelope->data ?? null;
            $problem = $envelope->problem ?? null;
            $revision = $envelope->revision ?? null;
            if (($envelope->envelope_kind ?? null) !== 'response'
                || ($envelope->operation_id ?? null) !== $operationId
                || ($envelope->traceparent ?? null) !== $trace
                || ($envelope->input_hash ?? null) !== $hash->value
                || !is_int($remaining) || $remaining < 0 || $remaining > WireDeadlineBudget::MAX_MS
                || !is_bool($envelope->replayed ?? null) || $outcome === null
                || ($revision !== null && !is_int($revision))
                || ($data !== null && !$data instanceof stdClass)
                || ($problem !== null && !$problem instanceof stdClass)
            ) {
                throw new InvalidArgumentException('Invalid signed response envelope.');
            }

            return new WireReceipt($operationId, $hash, new WireResult(
                $response->status, $outcome, $envelope->replayed, $data, $problem, $revision,
            ));
        } catch (JsonException|InvalidArgumentException|WireError) {
            return $this->unknown($request, new WireError('invalid_signature', 502, 'The Wire response could not be authenticated.', true));
        }
    }

    public function unknown(WireRequest $request, WireError $error): WireReceipt
    {
        return new WireReceipt(
            $request->header($this->headers->operationId()) ?? '',
            new JcsDigest($request->header($this->headers->digest()) ?? ''),
            $this->failure($error, $request->header('Traceparent'), WireOutcome::Unknown),
        );
    }

    public function failure(WireError $error, ?string $traceparent, WireOutcome $outcome = WireOutcome::NotApplied): WireResult
    {
        $code = str_replace('.', '_', $error->errorCode);
        $problem = (object) [
            'type' => 'urn:'.strtolower($this->headers->prefix).':error:'.$code,
            'title' => ucfirst(str_replace('_', ' ', $code)),
            'status' => $error->status,
            'detail' => $error->getMessage(),
            'error_code' => $code,
            'retryable' => $error->retryable,
            'trace_id' => $traceparent !== null && self::validTraceparent($traceparent)
                ? substr($traceparent, 3, 32) : bin2hex(random_bytes(16)),
        ];
        if ($error->retryAfter !== null) {
            $problem->retry_after = $error->retryAfter;
        }

        return new WireResult($error->status, $outcome, problem: $problem);
    }

    public function badRequest(WireError $error): WireResponse
    {
        return new WireResponse($error->status, [
            'Content-Type' => 'application/problem+json',
            'Cache-Control' => 'no-store',
        ], json_encode($this->failure($error, null)->problem, JSON_THROW_ON_ERROR));
    }

    /** @return array{string, JcsDigest} */
    private function inspectPayload(string $json): array
    {
        try {
            $canonical = $this->jcs->canonicalize($json, true);
            if (!str_starts_with($canonical, '{')) {
                throw new JsonException('Wire payload must be a JSON object.');
            }
            // Confirm that the qualified I-JSON object is representable by the application's PHP JSON decoder.
            json_decode($canonical, flags: JSON_THROW_ON_ERROR);
        } catch (DuplicateJsonKeyException) {
            throw new WireError('duplicate_json_key', 400, 'Wire payload contains a duplicate JSON key.');
        } catch (JsonException) {
            throw new WireError('invalid_json', 400, 'Wire payload must be a JSON object with safe integer numbers.');
        }

        return [$canonical, JcsDigest::ofCanonical($canonical)];
    }

    private function validateIdentity(WireOperation $operation, string $id, ?string $key, string $traceparent): void
    {
        if (preg_match(WireContext::UUID_V7, $id) !== 1 || !self::validTraceparent($traceparent)) {
            throw new WireError('invalid_request', 400, 'Invalid Wire operation ID or traceparent.');
        }
        if (($operation->mutation && $key === null)
            || ($key !== null && preg_match('/\A[A-Za-z0-9:._-]{1,128}\z/', $key) !== 1)
        ) {
            throw new WireError('invalid_idempotency_key', 400, 'Missing or invalid Wire idempotency key.');
        }
    }

    private static function validTraceparent(string $header): bool
    {
        return preg_match('/\A00-(?!0{32}-)[0-9a-f]{32}-(?!0{16}-)[0-9a-f]{16}-[0-9a-f]{2}\z/', $header) === 1;
    }

    private static function parseDeadline(?string $value): int
    {
        if ($value === null || preg_match('/\A(?:0|[1-9][0-9]{0,5})\z/', $value) !== 1
            || (int) $value > WireDeadlineBudget::MAX_MS
        ) {
            throw new WireError('invalid_deadline', 400, 'Invalid or missing Wire deadline header.');
        }

        return (int) $value;
    }

    private static function requestSigningString(
        WireOperation $operation,
        string $context,
        ?string $idempotencyKey,
        JcsDigest $digest,
        int $deadlineMs,
    ): string {
        return implode("\n", [
            'v1', $operation->method, $operation->path, $context, $idempotencyKey ?? '', $digest->value, (string) $deadlineMs,
        ]);
    }

    private function verifyResponseContext(mixed $claims, string $remoteCell): void
    {
        if (!$claims instanceof stdClass) {
            throw new InvalidArgumentException('Invalid Wire response context.');
        }
        $context = WireContext::fromClaims(get_object_vars($claims), $this->headers, true, isResponse: true);
        $this->verifier->verifyContext($context, $this->headers->localCell, ($this->unixMs)());
        if ($context->issuerCell !== $remoteCell) {
            throw new InvalidArgumentException('Invalid Wire response issuer.');
        }
    }

    /**
     * Bind the response to the exact request signature, HTTP status, and complete unsigned envelope.
     *
     * @param array<array-key, mixed> $envelope
     */
    private function responseSigningString(string $requestSignature, int $status, array $envelope): string
    {
        $canonical = $this->jcs->canonicalize(json_encode($envelope, JSON_THROW_ON_ERROR), true);

        return "v1-response\n".$requestSignature."\n".$status."\n".JcsDigest::ofCanonical($canonical)->value;
    }
}
