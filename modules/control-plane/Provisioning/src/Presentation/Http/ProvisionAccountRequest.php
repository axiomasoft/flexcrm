<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Provisioning\Presentation\Http {

    use FlexCrm\Modules\Provisioning\Contracts\ProvisionAccountCommand;
    use FlexCrm\Modules\Provisioning\Contracts\ProvisioningProblem;
    use FlexCrm\Modules\Provisioning\Infrastructure\ProvisioningWireCodec;
    use Illuminate\Contracts\Config\Repository;
    use Illuminate\Http\JsonResponse;
    use Illuminate\Http\Request;
    use JsonException;
    use RuntimeException;

    final readonly class ProvisionAccountRequest
    {
        public function __construct(private Repository $config) {}

        public function command(Request $request): ProvisionAccountCommand
        {
            [$body, $key] = $this->authenticate($request);
            try {
                $command = ProvisioningWireCodec::fromCanonical($body);
            } catch (JsonException) {
                throw ProvisionAccountCommand::problem('invalid_json', 400, 'The body contains a member name that cannot be decoded.');
            }
            if ($key === null || !hash_equals($command->signupKey, $key)) {
                throw ProvisionAccountCommand::problem('invalid_idempotency_key', 400, 'Idempotency-Key must match signup_key.');
            }
            return $command;
        }

        public function status(Request $request, string $id): void
        {
            [$body, $key] = $this->authenticate($request);
            if ($request->getContent() !== '' || $body !== '{}' || $key !== null
                || preg_match(ProvisionAccountCommand::UUID_V7, $id) !== 1) {
                throw ProvisionAccountCommand::problem('invalid_request', 400, 'Invalid saga status request.');
            }
        }

        /** @return array{string, ?string} */
        private function authenticate(Request $request): array
        {
            // This value must be set by the TLS terminator through a trusted FastCGI parameter.
            if ($request->server->get('SSL_CLIENT_VERIFY') !== 'SUCCESS') {
                throw ProvisionAccountCommand::problem('client_certificate_required', 401, 'A verified mTLS certificate is required.');
            }
            $trace = self::header($request, 'traceparent');
            if (!self::validTrace($trace)) {
                throw ProvisionAccountCommand::problem('invalid_traceparent', 400, 'A valid traceparent is required.');
            }
            $signature = self::header($request, 'FlexCrm-Signature');
            $contextSignature = self::header($request, 'FlexCrm-Context-Sig');
            if (($signature !== null && $contextSignature !== null)
                || preg_match('/\Av1;kid=([A-Za-z0-9_-]{1,64});ts=([0-9]{10});sig=([0-9a-f]{64})\z/',
                    $signature ?? $contextSignature ?? '', $parts) !== 1 || abs(time() - (int) $parts[2]) > 30) {
                throw self::invalidSignature();
            }
            $body = $request->getContent();
            if (strlen($body) > 65536) {
                throw ProvisionAccountCommand::problem('payload_too_large', 413, 'The provisioning payload exceeds its maximum size.');
            }
            $canonical = ProvisioningWireCodec::canonical($request->isMethod('GET') && $body === '' ? '{}' : $body);
            $digest = ProvisioningWireCodec::digest($canonical);
            if (!hash_equals($digest, self::header($request, 'X-FlexCrm-Content-Digest') ?? '')) {
                throw ProvisionAccountCommand::problem('invalid_content_digest', 400, 'Content digest does not match the canonical request.');
            }
            $key = self::header($request, 'Idempotency-Key');
            if ($key !== null && preg_match('/\A[A-Za-z0-9][A-Za-z0-9:._-]{2,190}\z/', $key) !== 1) {
                throw ProvisionAccountCommand::problem('invalid_idempotency_key', 400, 'Invalid provisioning idempotency key.');
            }
            $directory = $this->config->get('provisioning.signing_key_directory');
            if (!is_string($directory) || $directory === '') {
                throw new RuntimeException('Provisioning signing key mount is required.');
            }
            try {
                $secret = ProvisioningWireCodec::key($directory, $parts[1]);
            } catch (RuntimeException|JsonException) {
                throw self::invalidSignature();
            }
            $signed = implode("\n", ['provisioning-v1', $parts[1], $parts[2], $request->method(),
                $request->getPathInfo(), $key ?? '', $digest, $trace]);
            if (!hash_equals(hash_hmac('sha256', $signed, $secret), $parts[3])) {
                throw self::invalidSignature();
            }

            return [$canonical, $key];
        }

        private static function header(Request $request, string $name): ?string
        {
            $values = $request->headers->all($name);
            if (count($values) > 1) {
                throw ProvisionAccountCommand::problem('invalid_request', 400, 'Provisioning headers must be single-valued.');
            }

            return $values[0] ?? null;
        }

        private static function validTrace(?string $trace): bool
        {
            return $trace !== null && preg_match('/\A00-(?!0{32}-)[0-9a-f]{32}-(?!0{16}-)[0-9a-f]{16}-[0-9a-f]{2}\z/', $trace) === 1;
        }

        private static function invalidSignature(): ProvisioningProblem
        {
            return ProvisionAccountCommand::problem('invalid_signature', 401, 'Invalid or expired provisioning signature.');
        }

        public static function problem(Request $request, ProvisioningProblem $failure): JsonResponse
        {
            $trace = $request->headers->get('traceparent');
            $body = [
                'type' => 'urn:flexcrm:error:'.$failure->errorCode, 'title' => 'Provisioning request failed',
                'status' => $failure->status, 'detail' => $failure->getMessage(), 'error_code' => $failure->errorCode,
                'retryable' => $failure->retryable,
            ];
            if (self::validTrace($trace)) {
                $body['trace_id'] = substr($trace, 3, 32);
            } else {
                $body['trace_id'] = bin2hex(random_bytes(16));
            }
            $headers = ['Content-Type' => 'application/problem+json', 'Cache-Control' => 'no-store'];
            if ($failure->retryAfter !== null) {
                $headers['Retry-After'] = (string) $failure->retryAfter;
                $body['retry_after'] = $failure->retryAfter;
            }

            return new JsonResponse($body, $failure->status, $headers);
        }

        public static function unavailable(): ProvisioningProblem
        {
            return ProvisionAccountCommand::problem('provisioning_unavailable', 503, 'Provisioning is temporarily unavailable.', true, 1);
        }
    }
}

namespace FlexCrm\Modules\Provisioning\Infrastructure {

    use FlexChassis\Runtime\FileSecrets;
    use FlexChassis\Wire\Jcs\JcsCanonicalizer;
    use FlexChassis\Wire\Jcs\JcsDigest;
    use FlexCrm\Modules\Provisioning\Contracts\ProvisionAccountCommand;
    use JsonException;

    /** @internal Shared by the signed request parser and its contract tests. */
    final class ProvisioningWireCodec
    {
        public static function canonical(string $body): string
        {
            try {
                return (new JcsCanonicalizer())->canonicalize($body, zeroFloat: true);
            } catch (JsonException) {
                throw ProvisionAccountCommand::problem('invalid_json', 400, 'The body must be valid JSON with unique keys and exact numeric values.');
            }
        }

        public static function fromCanonical(string $canonical): ProvisionAccountCommand
        {
            return ProvisionAccountCommand::fromCanonical($canonical, static fn (array $projection): string =>
                self::digest(self::canonical(json_encode($projection, JSON_THROW_ON_ERROR))));
        }

        public static function digest(string $canonical): string
        {
            return JcsDigest::ofCanonical($canonical)->value;
        }

        public static function key(string $directory, string $id): string
        {
            return (new FileSecrets($directory))->key('provisioning.json', 32, $id)['key'];
        }
    }
}
