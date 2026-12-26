<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Infrastructure\Federation;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;

/**
 * Browser-facing F1 read-only sibling gateway guard (`execution/23-flex/specs/read.md`, `Z260`).
 *
 * Defaults to **disabled** (`enabled = false`) until both sides (`flexcrm` and `aifina`)
 * complete bilateral F1 read-only enforcement (disabling MCP and POST-create in F1 profile).
 * Enforces CRM session presence, CSRF (for POST), exact Origin allowlist, `Sec-Fetch-Site: same-origin`,
 * header smuggling rejection (no browser-supplied sibling tokens or cookies forwarded),
 * and a closed allowlist of the 6 F1 read-only routes.
 */
final readonly class SiblingF1ReadOnlyGatewayGuard
{
    private const array FORBIDDEN_CLIENT_HEADERS = [
        'x-axioma-sibling-token',
        'x-sibling-token',
        'x-flex-sibling-token',
        'x-sibling-access-token',
        'x-sibling-launch-token',
        'authorization',
        'proxy-authorization',
        'forwarded',
        'x-forwarded-host',
        'x-forwarded-proto',
        'x-forwarded-port',
        'x-forwarded-prefix',
        'x-forwarded-uri',
        'x-forwarded-scheme',
        'x-forwarded-for',
        'x-original-host',
        'x-original-url',
        'x-rewrite-url',
        'x-host',
        'x-http-method-override',
        'x-method-override',
        'x-installation-id',
        'x-flex-installation-id',
    ];

    /** @var list<string> Strict outbound allowlist; cookies, CSRF, tokens, Origin, Host, Referer, and Fetch Metadata never leave. */
    private const array ALLOWED_OUTBOUND_HEADERS = [
        'accept',
        'content-type',
        'x-correlation-id',
        'traceparent',
        'if-none-match',
        'if-modified-since',
    ];

    /** @var list<array{method: string, regex: string, operation: string}> */
    private const array ALLOWED_F1_ROUTES = [
        [
            'method' => 'GET',
            'regex' => '#\A/api/v1/seams/sibling/deals/[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}/invoices\z#',
            'operation' => 'f1.list_invoices',
        ],
        [
            'method' => 'GET',
            'regex' => '#\A/api/v1/seams/sibling/deals/[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}/invoices/[A-Za-z0-9_-]{1,128}\z#',
            'operation' => 'f1.get_invoice',
        ],
        [
            'method' => 'GET',
            'regex' => '#\A/api/v1/seams/sibling/screens/invoice\z#',
            'operation' => 'f1.screen_invoice',
        ],
        [
            'method' => 'POST',
            'regex' => '#\A/api/v1/seams/sibling/invoice/grid-window\z#',
            'operation' => 'f1.grid_window',
        ],
        [
            'method' => 'POST',
            'regex' => '#\A/api/v1/seams/sibling/invoice/form-preview\z#',
            'operation' => 'f1.form_preview',
        ],
        [
            'method' => 'GET',
            'regex' => '#\A/api/v1/seams/sibling/deals/[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}/invoices/[A-Za-z0-9_-]{1,128}/pdf\z#',
            'operation' => 'f1.invoice_pdf',
        ],
    ];

    /**
     * @param list<string> $allowedOrigins Exact origins (scheme + host + optional non-default port).
     */
    public function __construct(
        private array $allowedOrigins,
        private bool $enabled = false,
        private ?string $expectedInstallationId = null,
        private bool $requireHostHeader = false,
    ) {}

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    /**
     * Evaluates a browser request BEFORE forwarding to the sibling upstream or invoking C15.
     * Throws `DomainProblem` before any upstream call on every violation.
     *
     * @param array<string, string> $headers
     * @return array{
     *   allowed: true,
     *   operation: string,
     *   upstream_method: string,
     *   upstream_path: string,
     *   forwarded_headers: array<string, string>
     * }
     */
    #[\NoDiscard]
    public function authorizeBeforeForward(
        string $method,
        string $path,
        array $headers,
        ?string $sessionId,
        ?string $expectedCsrfToken,
        ?string $installationId = null,
    ): array {
        if (! $this->enabled) {
            throw new DomainProblem(
                category: ProblemCategory::Unavailable,
                errorCode: 'sibling.f1_profile_disabled',
                detail: 'F1 sibling read-only profile is disabled until bilateral enforcement is active.',
                httpStatusOverride: 503,
            );
        }

        if ($sessionId === null || trim($sessionId) === '') {
            throw new DomainProblem(
                category: ProblemCategory::Authentication,
                errorCode: 'sibling.session_required',
                detail: 'Active CRM host session is required; reload window after re-authenticating.',
                httpStatusOverride: 401,
            );
        }

        $normalizedHeaders = [];
        foreach ($headers as $name => $value) {
            if (preg_match('/[\r\n\0]/', $name) === 1 || preg_match('/[\r\n\0]/', $value) === 1) {
                throw self::forbidden(
                    'sibling.client_header_forbidden',
                    'Header names and values must not contain control characters.',
                );
            }
            $lower = strtolower($name);
            if (in_array($lower, self::FORBIDDEN_CLIENT_HEADERS, true)) {
                throw self::forbidden(
                    'sibling.client_header_forbidden',
                    sprintf('Browser callers must not supply header "%s".', $name),
                );
            }
            if (array_key_exists($lower, $normalizedHeaders)) {
                throw self::forbidden(
                    'sibling.duplicate_header_forbidden',
                    sprintf('Duplicate case-insensitive header "%s" is forbidden.', $lower),
                );
            }
            $normalizedHeaders[$lower] = $value;
        }

        $origin = isset($normalizedHeaders['origin']) ? trim($normalizedHeaders['origin']) : '';
        if ($origin === '' || $origin === 'null' || $origin === '*' || ! $this->isOriginAllowed($origin)) {
            throw self::forbidden(
                'sibling.origin_forbidden',
                'Request Origin is missing or not in the installation allowlist.',
            );
        }

        $hasHost = array_key_exists('host', $normalizedHeaders);
        if ($this->requireHostHeader && ! $hasHost) {
            throw self::forbidden(
                'sibling.host_mismatch',
                'Request Host header is required and must match the installation Origin.',
            );
        }
        if ($hasHost && ! self::hostMatchesOrigin($normalizedHeaders['host'], $origin)) {
            throw self::forbidden(
                'sibling.host_mismatch',
                'Request Host header does not match the validated installation Origin.',
            );
        }

        $this->assertInstallationBinding($installationId);

        $secFetchSite = $normalizedHeaders['sec-fetch-site'] ?? '';
        if ($secFetchSite !== 'same-origin') {
            throw self::forbidden(
                'sibling.fetch_metadata_denied',
                'Request Sec-Fetch-Site must be strictly "same-origin".',
            );
        }

        $upperMethod = strtoupper(trim($method));
        if ($upperMethod !== 'GET' && $upperMethod !== 'POST') {
            throw self::forbidden(
                'sibling.f1_write_forbidden',
                sprintf('HTTP method "%s" is not permitted in F1 read-only profile.', $upperMethod),
            );
        }

        if ($upperMethod === 'POST') {
            $csrf = $normalizedHeaders['x-csrf-token'] ?? '';
            if (
                $expectedCsrfToken === null
                || trim($expectedCsrfToken) === ''
                || $csrf === ''
                || ! hash_equals($expectedCsrfToken, $csrf)
            ) {
                throw self::forbidden(
                    'sibling.csrf_invalid',
                    'Valid CSRF token is required for F1 read-only POST queries.',
                );
            }
        }

        if (
            $path === ''
            || ! str_starts_with($path, '/')
            || str_contains($path, '..')
            || str_contains($path, '//')
            || str_contains($path, '\\')
            || str_contains($path, '?')
            || str_contains($path, '#')
            || preg_match('/[\r\n\0]/', $path) === 1
            || preg_match('/%2e|%2f|%5c|%252e|%252f|%255c|%00/i', $path) === 1
        ) {
            throw self::forbidden(
                'sibling.route_forbidden',
                'Invalid or smuggled sibling gateway path.',
            );
        }

        if (
            $path === '/mcp/v1'
            || $path === '/mcp'
            || str_starts_with($path, '/mcp/')
            || str_ends_with($path, '/mcp')
        ) {
            throw self::forbidden(
                'sibling.f1_mcp_forbidden',
                'MCP endpoints are outside the F1 read-only sibling contract.',
            );
        }

        $matchedOperation = null;
        foreach (self::ALLOWED_F1_ROUTES as $rule) {
            if ($rule['method'] === $upperMethod && preg_match($rule['regex'], $path) === 1) {
                $matchedOperation = $rule['operation'];
                break;
            }
        }

        if ($matchedOperation === null) {
            if ($upperMethod !== 'GET') {
                throw self::forbidden(
                    'sibling.f1_write_forbidden',
                    sprintf('Mutating or unregistered %s request to "%s" is forbidden in F1 read-only profile.', $upperMethod, $path),
                );
            }

            throw self::forbidden(
                'sibling.route_forbidden',
                sprintf('Route "%s %s" is not allowlisted in F1 read-only profile.', $upperMethod, $path),
            );
        }

        $forwardedHeaders = [];
        foreach ($headers as $name => $value) {
            if (! in_array(strtolower($name), self::ALLOWED_OUTBOUND_HEADERS, true)) {
                continue;
            }
            $forwardedHeaders[$name] = $value;
        }

        return [
            'allowed' => true,
            'operation' => $matchedOperation,
            'upstream_method' => $upperMethod,
            'upstream_path' => $path,
            'forwarded_headers' => $forwardedHeaders,
        ];
    }

    private function assertInstallationBinding(?string $installationId): void
    {
        if ($this->expectedInstallationId === null) {
            if ($installationId !== null) {
                throw self::forbidden(
                    'sibling.installation_binding_mismatch',
                    'Installation binding was supplied but gateway has no expected installation configured.',
                );
            }

            return;
        }

        $expected = trim($this->expectedInstallationId);
        $actual = $installationId !== null ? trim($installationId) : '';
        if ($expected === '' || $actual === '' || ! hash_equals($expected, $actual)) {
            throw self::forbidden(
                'sibling.installation_binding_mismatch',
                'Request installation binding does not match this CRM installation.',
            );
        }
    }

    private static function hostMatchesOrigin(string $rawHost, string $origin): bool
    {
        $host = strtolower(trim($rawHost));
        if ($host === '') {
            return false;
        }

        $parsed = parse_url($origin);
        if (! is_array($parsed) || ! isset($parsed['scheme'], $parsed['host'])) {
            return false;
        }

        $scheme = strtolower($parsed['scheme']);
        if ($scheme !== 'https' && $scheme !== 'http') {
            return false;
        }

        $defaultPort = $scheme === 'https' ? 443 : 80;
        $originHost = strtolower($parsed['host']);
        $originPort = $parsed['port'] ?? $defaultPort;
        $expectedAuthority = $originPort === $defaultPort
            ? $originHost
            : sprintf('%s:%d', $originHost, $originPort);

        $normalizedHost = $host;
        if (str_ends_with($normalizedHost, ':'.$defaultPort)) {
            $normalizedHost = substr($normalizedHost, 0, -(strlen((string) $defaultPort) + 1));
        }

        return hash_equals($expectedAuthority, $normalizedHost);
    }

    private function isOriginAllowed(string $origin): bool
    {
        foreach ($this->allowedOrigins as $allowed) {
            $trimmed = trim($allowed);
            if ($trimmed === '' || $trimmed === 'null' || $trimmed === '*') {
                continue;
            }
            if (hash_equals($trimmed, $origin)) {
                return true;
            }
        }

        return false;
    }

    private static function forbidden(string $code, string $detail): DomainProblem
    {
        return new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: $code,
            detail: $detail,
            httpStatusOverride: 403,
        );
    }
}
