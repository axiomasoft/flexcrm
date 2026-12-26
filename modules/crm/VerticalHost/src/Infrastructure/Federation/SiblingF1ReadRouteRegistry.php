<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Infrastructure\Federation;

use FlexChassis\Kernel\Json\DuplicateJsonKeyException;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use JsonException;

/**
 * Closed F1 read-only route registry (`execution/23-flex/specs/read.md` § «Маршруты», `C16b`, `Z260`, `Z264`).
 *
 * Single source of truth shared by `SiblingF1ReadOnlyGatewayGuard` and `SiblingServerLaunchAdapter`.
 * Matches `aifina_bridges::sibling::delegated_read_operation` 1-to-1 for all 6 canonical operations.
 */
final readonly class SiblingF1ReadRouteRegistry
{
    public const string PREFIX = '/api/v1/seams/sibling';
    public const string SUPPORTED_UI_SCHEMA = 'aifina.ui/v2';
    public const int MAX_ROWS = 50;
    public const int GRID_WINDOW_MAX_BODY_BYTES = 16_384;
    public const int FORM_PREVIEW_MAX_BODY_BYTES = 8_192;

    private const string UUIDV7_REGEX = '[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}';
    private const string INVOICE_ID_REGEX = '[A-Za-z0-9_-]{1,128}';

    /** @var list<string> */
    private const array ALLOWED_GRID_BODY_KEYS = ['dealUuid', 'snapshot', 'filter', 'sort', 'cursor', 'limit'];

    /** @var list<string> */
    private const array ALLOWED_GRID_FILTER_KEYS = ['status', 'number', 'dateFrom', 'dateTo', 'currency'];

    /** @var list<string> */
    private const array ALLOWED_GRID_SORT_FIELDS = ['date', 'number', 'totalGross', 'paid', 'balance', 'status'];

    /** @var list<string> */
    private const array ALLOWED_PREVIEW_BODY_KEYS = ['dealUuid', 'invoiceId', 'snapshot', 'revision', 'fields'];

    /** @var list<string> */
    private const array ALLOWED_INVOICE_FIELDS = [
        'invoiceId',
        'number',
        'date',
        'status',
        'totalGross',
        'paid',
        'balance',
        'currency',
        'version',
        'revision',
        'snapshot',
        'allowedActions',
    ];

    /** @var list<string> */
    private const array ALLOWED_RESPONSE_ENVELOPE_KEYS = [
        'data',
        'meta',
        'dealUuid',
        'orgId',
        'role',
        'invoices',
        'rows',
        'nextCursor',
        'snapshot',
        'version',
        'revision',
        'schema',
        'catalogVersion',
        'fields',
        'invoiceId',
        'number',
        'date',
        'status',
        'totalGross',
        'paid',
        'balance',
        'currency',
        'allowedActions',
        'minor',
    ];

    /** @var list<string> */
    private const array FORBIDDEN_COMMAND_KEYS = [
        'command',
        'commands',
        'edit',
        'mutation',
        'mutations',
        'patch',
        'changes',
        'draft',
        'draftid',
        'formsessionid',
        'sessionid',
        'manualmemo',
        'ledger.manual_memo',
        'operations',
        'op',
        'action',
    ];

    /** @var list<string> */
    private const array ALLOWED_READ_ACTIONS = ['view', 'open', 'pdf', 'download_pdf'];

    /**
     * Closed table of the 6 F1 read-only route definitions.
     *
     * @var list<array{
     *   operation: string,
     *   gateway_operation: string,
     *   method: 'GET'|'POST',
     *   template: string,
     *   regex: string,
     *   required_permission: string,
     *   deal_scoped: bool,
     *   max_body_bytes: int,
     *   content_type: ?string,
     *   accept: string,
     *   allowed_query_keys: list<string>,
     *   response_schema: string
     * }>
     */
    private const array ROUTES = [
        [
            'operation' => 'deals.invoices.list',
            'gateway_operation' => 'f1.list_invoices',
            'method' => 'GET',
            'template' => '/api/v1/seams/sibling/deals/{dealUuid}/invoices',
            'regex' => '#\A/api/v1/seams/sibling/deals/('.self::UUIDV7_REGEX.')/invoices\z#',
            'required_permission' => 'doc.primary.read',
            'deal_scoped' => true,
            'max_body_bytes' => 0,
            'content_type' => null,
            'accept' => 'application/json',
            'allowed_query_keys' => ['cursor', 'limit'],
            'response_schema' => 'f1.deal_invoices_list/v1',
        ],
        [
            'operation' => 'deals.invoices.get',
            'gateway_operation' => 'f1.get_invoice',
            'method' => 'GET',
            'template' => '/api/v1/seams/sibling/deals/{dealUuid}/invoices/{invoiceId}',
            'regex' => '#\A/api/v1/seams/sibling/deals/('.self::UUIDV7_REGEX.')/invoices/('.self::INVOICE_ID_REGEX.')\z#',
            'required_permission' => 'doc.primary.read',
            'deal_scoped' => true,
            'max_body_bytes' => 0,
            'content_type' => null,
            'accept' => 'application/json',
            'allowed_query_keys' => ['revision', 'snapshot'],
            'response_schema' => 'f1.deal_invoice_detail/v1',
        ],
        [
            'operation' => 'deals.invoices.pdf',
            'gateway_operation' => 'f1.invoice_pdf',
            'method' => 'GET',
            'template' => '/api/v1/seams/sibling/deals/{dealUuid}/invoices/{invoiceId}/pdf',
            'regex' => '#\A/api/v1/seams/sibling/deals/('.self::UUIDV7_REGEX.')/invoices/('.self::INVOICE_ID_REGEX.')/pdf\z#',
            'required_permission' => 'doc.primary.read',
            'deal_scoped' => true,
            'max_body_bytes' => 0,
            'content_type' => null,
            'accept' => 'application/pdf',
            'allowed_query_keys' => ['revision'],
            'response_schema' => 'application/pdf',
        ],
        [
            'operation' => 'screens.invoice',
            'gateway_operation' => 'f1.screen_invoice',
            'method' => 'GET',
            'template' => '/api/v1/seams/sibling/screens/invoice',
            'regex' => '#\A/api/v1/seams/sibling/screens/invoice\z#',
            'required_permission' => 'doc.primary.read',
            'deal_scoped' => false,
            'max_body_bytes' => 0,
            'content_type' => null,
            'accept' => 'application/json',
            'allowed_query_keys' => ['version'],
            'response_schema' => self::SUPPORTED_UI_SCHEMA,
        ],
        [
            'operation' => 'invoice.grid_window',
            'gateway_operation' => 'f1.grid_window',
            'method' => 'POST',
            'template' => '/api/v1/seams/sibling/invoice/grid-window',
            'regex' => '#\A/api/v1/seams/sibling/invoice/grid-window\z#',
            'required_permission' => 'doc.primary.read',
            'deal_scoped' => true,
            'max_body_bytes' => self::GRID_WINDOW_MAX_BODY_BYTES,
            'content_type' => 'application/json',
            'accept' => 'application/json',
            'allowed_query_keys' => [],
            'response_schema' => 'f1.invoice_grid_window/v1',
        ],
        [
            'operation' => 'invoice.form_preview',
            'gateway_operation' => 'f1.form_preview',
            'method' => 'POST',
            'template' => '/api/v1/seams/sibling/invoice/form-preview',
            'regex' => '#\A/api/v1/seams/sibling/invoice/form-preview\z#',
            'required_permission' => 'doc.primary.read',
            'deal_scoped' => true,
            'max_body_bytes' => self::FORM_PREVIEW_MAX_BODY_BYTES,
            'content_type' => 'application/json',
            'accept' => 'application/json',
            'allowed_query_keys' => [],
            'response_schema' => 'f1.invoice_form_preview/v1',
        ],
    ];

    /**
     * @return list<array{
     *   operation: string,
     *   gateway_operation: string,
     *   method: 'GET'|'POST',
     *   template: string,
     *   regex: string,
     *   required_permission: string,
     *   deal_scoped: bool,
     *   max_body_bytes: int,
     *   content_type: ?string,
     *   accept: string,
     *   allowed_query_keys: list<string>,
     *   response_schema: string
     * }>
     */
    public static function all(): array
    {
        return self::ROUTES;
    }

    /**
     * @return array{
     *   operation: string,
     *   gateway_operation: string,
     *   method: 'GET'|'POST',
     *   template: string,
     *   regex: string,
     *   required_permission: string,
     *   deal_scoped: bool,
     *   max_body_bytes: int,
     *   content_type: ?string,
     *   accept: string,
     *   allowed_query_keys: list<string>,
     *   response_schema: string
     * }|null
     */
    public static function findByOperation(string $operation): ?array
    {
        foreach (self::ROUTES as $route) {
            if ($route['operation'] === $operation) {
                return $route;
            }
        }

        return null;
    }

    /**
     * @return array{
     *   operation: string,
     *   gateway_operation: string,
     *   method: 'GET'|'POST',
     *   template: string,
     *   regex: string,
     *   required_permission: string,
     *   deal_scoped: bool,
     *   max_body_bytes: int,
     *   content_type: ?string,
     *   accept: string,
     *   allowed_query_keys: list<string>,
     *   response_schema: string,
     *   deal_uuid: ?string,
     *   invoice_id: ?string
     * }|null
     */
    public static function matchMethodAndPath(string $method, string $path): ?array
    {
        $upper = strtoupper(trim($method));
        foreach (self::ROUTES as $route) {
            if ($route['method'] !== $upper) {
                continue;
            }
            if (preg_match($route['regex'], $path, $matches) === 1) {
                $dealUuid = null;
                $invoiceId = null;
                if (in_array($route['operation'], ['deals.invoices.list', 'deals.invoices.get', 'deals.invoices.pdf'], true)) {
                    $dealUuid = $matches[1] ?? null;
                }
                if (in_array($route['operation'], ['deals.invoices.get', 'deals.invoices.pdf'], true)) {
                    $invoiceId = $matches[2] ?? null;
                }

                return [
                    ...$route,
                    'deal_uuid' => $dealUuid,
                    'invoice_id' => $invoiceId,
                ];
            }
        }

        return null;
    }

    /**
     * Server-side target construction from a canonical operation and validated typed parameters.
     * Arbitrary client URLs or undeclared query parameters are rejected fail closed.
     *
     * @param array<string, string> $pathParams
     * @param array<string, string|int> $queryParams
     * @return array{
     *   operation: string,
     *   method: 'GET'|'POST',
     *   path: string,
     *   query_string: string,
     *   target: string,
     *   accept: string,
     *   deal_uuid: ?string,
     *   invoice_id: ?string,
     *   response_schema: string
     * }
     */
    #[\NoDiscard]
    public static function buildServerTarget(
        string $operation,
        array $pathParams = [],
        array $queryParams = [],
    ): array {
        $route = self::findByOperation($operation);
        if ($route === null) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'sibling.operation_forbidden',
                detail: sprintf('Operation "%s" is not in the closed F1 read-only route table.', $operation),
                httpStatusOverride: 403,
            );
        }

        $dealUuid = null;
        $invoiceId = null;

        switch ($operation) {
            case 'deals.invoices.list':
                self::assertExactKeys($pathParams, ['dealUuid'], 'path');
                $dealUuid = self::requireUuidV7($pathParams['dealUuid'], 'dealUuid');
                $path = self::PREFIX.'/deals/'.$dealUuid.'/invoices';
                break;

            case 'deals.invoices.get':
                self::assertExactKeys($pathParams, ['dealUuid', 'invoiceId'], 'path');
                $dealUuid = self::requireUuidV7($pathParams['dealUuid'], 'dealUuid');
                $invoiceId = self::requireInvoiceId($pathParams['invoiceId']);
                $path = self::PREFIX.'/deals/'.$dealUuid.'/invoices/'.$invoiceId;
                break;

            case 'deals.invoices.pdf':
                self::assertExactKeys($pathParams, ['dealUuid', 'invoiceId'], 'path');
                $dealUuid = self::requireUuidV7($pathParams['dealUuid'], 'dealUuid');
                $invoiceId = self::requireInvoiceId($pathParams['invoiceId']);
                $path = self::PREFIX.'/deals/'.$dealUuid.'/invoices/'.$invoiceId.'/pdf';
                break;

            case 'screens.invoice':
                self::assertExactKeys($pathParams, [], 'path');
                $path = self::PREFIX.'/screens/invoice';
                break;

            case 'invoice.grid_window':
                self::assertExactKeys($pathParams, [], 'path');
                $path = self::PREFIX.'/invoice/grid-window';
                break;

            case 'invoice.form_preview':
                self::assertExactKeys($pathParams, [], 'path');
                $path = self::PREFIX.'/invoice/form-preview';
                break;

            default:
                throw new DomainProblem(
                    category: ProblemCategory::Authorization,
                    errorCode: 'sibling.operation_forbidden',
                    detail: sprintf('Unsupported F1 operation "%s".', $operation),
                    httpStatusOverride: 403,
                );
        }

        $normalizedQuery = [];
        foreach ($queryParams as $key => $value) {
            if (! in_array($key, $route['allowed_query_keys'], true)) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'sibling.query_param_forbidden',
                    detail: sprintf('Query parameter "%s" is not allowed for operation "%s".', $key, $operation),
                    httpStatusOverride: 400,
                );
            }

            if ($key === 'limit') {
                $limit = is_int($value) ? $value : (ctype_digit($value) ? (int) $value : -1);
                if ($limit < 1 || $limit > self::MAX_ROWS) {
                    throw new DomainProblem(
                        category: ProblemCategory::Validation,
                        errorCode: 'sibling.limit_out_of_bounds',
                        detail: sprintf('Query limit must be within 1..=%d.', self::MAX_ROWS),
                        httpStatusOverride: 400,
                    );
                }
                $normalizedQuery[$key] = (string) $limit;
                continue;
            }

            $strVal = is_int($value) ? (string) $value : $value;
            if ($strVal === '' || strlen($strVal) > 512 || preg_match('/[\r\n\0]/', $strVal) === 1) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'sibling.query_param_invalid',
                    detail: sprintf('Query parameter "%s" is empty, too long, or contains control characters.', $key),
                    httpStatusOverride: 400,
                );
            }
            $normalizedQuery[$key] = $strVal;
        }

        ksort($normalizedQuery);
        $queryString = http_build_query($normalizedQuery, '', '&', PHP_QUERY_RFC3986);
        $target = $queryString !== '' ? $path.'?'.$queryString : $path;

        return [
            'operation' => $route['operation'],
            'method' => $route['method'],
            'path' => $path,
            'query_string' => $queryString,
            'target' => $target,
            'accept' => $route['accept'],
            'deal_uuid' => $dealUuid,
            'invoice_id' => $invoiceId,
            'response_schema' => $route['response_schema'],
        ];
    }

    /**
     * Validates request body strictly for the given operation and returns canonical JCS body + extracted dealUuid.
     * Rejects non-empty GET bodies, oversized payloads, duplicate JSON keys (`S02`), floats (`zeroFloat`),
     * undeclared keys, command/edit fields, invalid filters/sorts, and out-of-range limits.
     *
     * @return array{canonical_body: string, deal_uuid: ?string, invoice_id: ?string, snapshot: ?string}
     */
    #[\NoDiscard]
    public static function validateRequestBody(string $operation, string $rawBody, ?string $expectedSnapshot = null): array
    {
        $route = self::findByOperation($operation);
        if ($route === null) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'sibling.operation_forbidden',
                detail: sprintf('Operation "%s" is not in the closed F1 read-only route table.', $operation),
                httpStatusOverride: 403,
            );
        }

        if ($route['method'] === 'GET') {
            if ($rawBody !== '') {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'sibling.request_body_forbidden',
                    detail: sprintf('GET operation "%s" must have an empty request body.', $operation),
                    httpStatusOverride: 400,
                );
            }

            return ['canonical_body' => '', 'deal_uuid' => null, 'invoice_id' => null, 'snapshot' => null];
        }

        if ($rawBody === '' || strlen($rawBody) > $route['max_body_bytes']) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'sibling.request_body_invalid',
                detail: sprintf('POST operation "%s" requires a JSON body within 1..=%d bytes.', $operation, $route['max_body_bytes']),
                httpStatusOverride: 400,
            );
        }

        $jcs = new JcsCanonicalizer();
        try {
            $canonical = $jcs->canonicalize($rawBody, true);
            /** @var mixed $decoded */
            $decoded = json_decode($canonical, true, 16, JSON_THROW_ON_ERROR);
        } catch (DuplicateJsonKeyException|JsonException) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'sibling.request_body_invalid',
                detail: 'Request body must be valid RFC 8785 JSON with no duplicate keys or floats.',
                httpStatusOverride: 400,
            );
        }

        if (! is_array($decoded) || array_is_list($decoded)) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'sibling.request_body_invalid',
                detail: 'Request body must be a JSON object.',
                httpStatusOverride: 400,
            );
        }

        self::assertNoForbiddenCommandKeys($decoded);

        if ($operation === 'invoice.grid_window') {
            return self::validateGridWindowBody($decoded, $canonical, $expectedSnapshot);
        }

        if ($operation === 'invoice.form_preview') {
            return self::validateFormPreviewBody($decoded, $canonical, $expectedSnapshot);
        }

        throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'sibling.operation_forbidden',
            detail: sprintf('Unsupported POST operation "%s".', $operation),
            httpStatusOverride: 403,
        );
    }

    /**
     * Validates raw query string parameters against the route's allowlist before invoking C15.
     * Rejects duplicate keys, unknown keys, CRLF/NUL, and out-of-range limits.
     *
     * @return array<string, string>
     */
    #[\NoDiscard]
    public static function validateQueryString(string $operation, string $queryString): array
    {
        $route = self::findByOperation($operation);
        if ($route === null) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'sibling.operation_forbidden',
                detail: sprintf('Operation "%s" is not allowed.', $operation),
                httpStatusOverride: 403,
            );
        }

        if ($queryString === '') {
            return [];
        }

        if (str_starts_with($queryString, '?') || str_contains($queryString, '#') || preg_match('/[\r\n\0]/', $queryString) === 1) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'sibling.query_param_invalid',
                detail: 'Invalid query string syntax.',
                httpStatusOverride: 400,
            );
        }

        $parsed = [];
        foreach (explode('&', $queryString) as $pair) {
            if ($pair === '') {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'sibling.query_param_invalid',
                    detail: 'Empty query parameter segment is forbidden.',
                    httpStatusOverride: 400,
                );
            }
            $eqPos = strpos($pair, '=');
            $rawKey = $eqPos === false ? $pair : substr($pair, 0, $eqPos);
            $rawVal = $eqPos === false ? '' : substr($pair, $eqPos + 1);
            $key = rawurldecode($rawKey);
            $val = rawurldecode($rawVal);

            if (array_key_exists($key, $parsed)) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'sibling.query_param_forbidden',
                    detail: sprintf('Duplicate query parameter "%s" is forbidden.', $key),
                    httpStatusOverride: 400,
                );
            }
            if (! in_array($key, $route['allowed_query_keys'], true)) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'sibling.query_param_forbidden',
                    detail: sprintf('Query parameter "%s" is not allowed for operation "%s".', $key, $operation),
                    httpStatusOverride: 400,
                );
            }
            if ($key === 'limit' && (preg_match('/\A[0-9]+\z/', $val) !== 1 || (int) $val < 1 || (int) $val > self::MAX_ROWS)) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'sibling.limit_out_of_bounds',
                    detail: sprintf('Query limit must be within 1..=%d.', self::MAX_ROWS),
                    httpStatusOverride: 400,
                );
            }
            if ($val === '' || strlen($val) > 512 || preg_match('/[\r\n\0]/', $val) === 1) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'sibling.query_param_invalid',
                    detail: sprintf('Query parameter "%s" is empty, too long, or contains control characters.', $key),
                    httpStatusOverride: 400,
                );
            }
            $parsed[$key] = $val;
        }

        return $parsed;
    }

    /**
     * Strictly verifies upstream response Content-Type matches the route contract.
     *
     * @param array<string, string> $responseHeaders
     */
    public static function assertResponseContentType(string $operation, array $responseHeaders, bool $requireHeader = true): void
    {
        $route = self::findByOperation($operation);
        if ($route === null) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'sibling.operation_forbidden',
                detail: sprintf('Unknown F1 operation "%s".', $operation),
                httpStatusOverride: 403,
            );
        }

        $contentType = null;
        foreach ($responseHeaders as $name => $value) {
            if (strtolower($name) === 'content-type') {
                $contentType = strtolower(trim(explode(';', $value, 2)[0]));
                break;
            }
        }

        if ($contentType === null || $contentType === '') {
            if (! $requireHeader) {
                return;
            }
            throw new DomainProblem(
                category: ProblemCategory::Unavailable,
                errorCode: 'sibling.response_type_mismatch',
                detail: sprintf('Missing Content-Type header on F1 response for "%s".', $operation),
                httpStatusOverride: 502,
            );
        }

        if (! hash_equals($route['accept'], $contentType)) {
            throw new DomainProblem(
                category: ProblemCategory::Unavailable,
                errorCode: 'sibling.response_type_mismatch',
                detail: sprintf('Expected Content-Type "%s" for "%s", got "%s".', $route['accept'], $operation, $contentType),
                httpStatusOverride: 502,
            );
        }
    }

    /**
     * Validates F1 read response payloads (`Z264`): rejects unsupported schemas, manual commands,
     * foreign fields, stale snapshots/versions, mismatched scope (`orgId`/`dealUuid`/`role`), and float money.
     *
     * @return array<string, mixed>|null
     */
    #[\NoDiscard]
    public static function validateResponsePayload(
        string $operation,
        string $body,
        ?string $expectedDealUuid = null,
        ?string $expectedOrgId = null,
        ?string $expectedRole = null,
        ?string $expectedSnapshot = null,
    ): ?array {
        $route = self::findByOperation($operation);
        if ($route === null) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'sibling.operation_forbidden',
                detail: sprintf('Unknown F1 operation "%s".', $operation),
                httpStatusOverride: 403,
            );
        }

        if ($route['accept'] === 'application/pdf') {
            if (! str_starts_with($body, '%PDF-')) {
                throw new DomainProblem(
                    category: ProblemCategory::Unavailable,
                    errorCode: 'sibling.response_schema_invalid',
                    detail: 'PDF response does not start with a valid PDF header.',
                    httpStatusOverride: 502,
                );
            }

            return null;
        }

        $jcs = new JcsCanonicalizer();
        try {
            $canonical = $jcs->canonicalize($body, true);
            /** @var mixed $decoded */
            $decoded = json_decode($canonical, true, 32, JSON_THROW_ON_ERROR);
        } catch (DuplicateJsonKeyException|JsonException) {
            throw new DomainProblem(
                category: ProblemCategory::Unavailable,
                errorCode: 'sibling.response_schema_invalid',
                detail: 'Response payload is not valid duplicate-free zero-float JSON.',
                httpStatusOverride: 502,
            );
        }

        if (! is_array($decoded) || array_is_list($decoded)) {
            throw new DomainProblem(
                category: ProblemCategory::Unavailable,
                errorCode: 'sibling.response_schema_invalid',
                detail: 'Response payload must be a JSON object.',
                httpStatusOverride: 502,
            );
        }

        /** @var array<string, mixed> $obj */
        $obj = $decoded;
        self::assertNoForbiddenCommandKeys($obj);
        self::assertSafeResponsePayload($obj);

        if ($operation === 'screens.invoice') {
            $schema = $obj['schema'] ?? null;
            if ($schema !== self::SUPPORTED_UI_SCHEMA) {
                throw new DomainProblem(
                    category: ProblemCategory::Unavailable,
                    errorCode: 'sibling.response_schema_unsupported',
                    detail: sprintf('Expected UI schema "%s" for screens.invoice.', self::SUPPORTED_UI_SCHEMA),
                    httpStatusOverride: 502,
                );
            }
            if (isset($obj['fields']) && is_array($obj['fields'])) {
                foreach ($obj['fields'] as $field) {
                    if (! is_string($field) || ! in_array($field, self::ALLOWED_INVOICE_FIELDS, true)) {
                        throw new DomainProblem(
                            category: ProblemCategory::Unavailable,
                            errorCode: 'sibling.response_foreign_field',
                            detail: 'Screen schema declared a foreign or non-read-only field.',
                            httpStatusOverride: 502,
                        );
                    }
                }
            }
        }

        // Scope check (discard response if orgId / dealUuid / role drifted).
        $scopeSource = isset($obj['data']) && is_array($obj['data']) && ! array_is_list($obj['data'])
            ? $obj['data']
            : $obj;

        if ($expectedDealUuid !== null && array_key_exists('dealUuid', $scopeSource) && $scopeSource['dealUuid'] !== $expectedDealUuid) {
            throw new DomainProblem(
                category: ProblemCategory::PreconditionFailed,
                errorCode: 'sibling.response_scope_changed',
                detail: 'Response dealUuid does not match requested deal scope.',
                httpStatusOverride: 409,
            );
        }
        if ($expectedOrgId !== null && array_key_exists('orgId', $scopeSource) && $scopeSource['orgId'] !== $expectedOrgId) {
            throw new DomainProblem(
                category: ProblemCategory::PreconditionFailed,
                errorCode: 'sibling.response_scope_changed',
                detail: 'Response orgId does not match active company scope.',
                httpStatusOverride: 409,
            );
        }
        if ($expectedRole !== null && array_key_exists('role', $scopeSource) && $scopeSource['role'] !== $expectedRole) {
            throw new DomainProblem(
                category: ProblemCategory::PreconditionFailed,
                errorCode: 'sibling.response_scope_changed',
                detail: 'Response role does not match active role scope.',
                httpStatusOverride: 409,
            );
        }
        if ($expectedSnapshot !== null && array_key_exists('snapshot', $scopeSource) && $scopeSource['snapshot'] !== $expectedSnapshot) {
            throw new DomainProblem(
                category: ProblemCategory::PreconditionFailed,
                errorCode: 'sibling.snapshot_stale',
                detail: 'Response snapshot does not match requested snapshot; reload window.',
                httpStatusOverride: 409,
            );
        }

        // Row limit enforcement (<= 50 rows).
        foreach (['invoices', 'rows'] as $listKey) {
            if (isset($scopeSource[$listKey]) && is_array($scopeSource[$listKey]) && count($scopeSource[$listKey]) > self::MAX_ROWS) {
                throw new DomainProblem(
                    category: ProblemCategory::Unavailable,
                    errorCode: 'sibling.response_limit_exceeded',
                    detail: sprintf('Response "%s" exceeded %d-row F1 maximum.', $listKey, self::MAX_ROWS),
                    httpStatusOverride: 502,
                );
            }
        }

        return $obj;
    }

    /**
     * @param array<array-key, mixed> $decoded
     * @return array{canonical_body: string, deal_uuid: string, invoice_id: null, snapshot: string}
     */
    private static function validateGridWindowBody(array $decoded, string $canonical, ?string $expectedSnapshot): array
    {
        foreach (array_keys($decoded) as $key) {
            if (! is_string($key) || ! in_array($key, self::ALLOWED_GRID_BODY_KEYS, true)) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'sibling.request_field_forbidden',
                    detail: sprintf('Field "%s" is not allowed in invoice.grid_window request.', (string) $key),
                    httpStatusOverride: 400,
                );
            }
        }

        $dealUuid = self::requireUuidV7($decoded['dealUuid'] ?? null, 'dealUuid');
        $snapshot = self::requireSnapshot($decoded['snapshot'] ?? null, $expectedSnapshot);

        if (array_key_exists('limit', $decoded)) {
            if (! is_int($decoded['limit']) || $decoded['limit'] < 1 || $decoded['limit'] > self::MAX_ROWS) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'sibling.limit_out_of_bounds',
                    detail: sprintf('Grid window limit must be within 1..=%d.', self::MAX_ROWS),
                    httpStatusOverride: 400,
                );
            }
        }

        if (array_key_exists('filter', $decoded)) {
            $filter = $decoded['filter'];
            if (! is_array($filter) || array_is_list($filter)) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'sibling.filter_forbidden',
                    detail: 'Grid window filter must be a JSON object.',
                    httpStatusOverride: 400,
                );
            }
            foreach ($filter as $fk => $fv) {
                if (! is_string($fk) || ! in_array($fk, self::ALLOWED_GRID_FILTER_KEYS, true) || (! is_string($fv) && $fv !== null)) {
                    throw new DomainProblem(
                        category: ProblemCategory::Validation,
                        errorCode: 'sibling.filter_forbidden',
                        detail: sprintf('Grid filter field "%s" is not allowlisted.', (string) $fk),
                        httpStatusOverride: 400,
                    );
                }
            }
        }

        if (array_key_exists('sort', $decoded)) {
            $sort = $decoded['sort'];
            if (! is_array($sort) || array_is_list($sort)) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'sibling.sort_forbidden',
                    detail: 'Grid window sort must be a JSON object with field and dir.',
                    httpStatusOverride: 400,
                );
            }
            $field = $sort['field'] ?? null;
            $dir = $sort['dir'] ?? null;
            if (
                count($sort) !== 2
                || ! is_string($field)
                || ! in_array($field, self::ALLOWED_GRID_SORT_FIELDS, true)
                || ! is_string($dir)
                || ! in_array($dir, ['asc', 'desc'], true)
            ) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'sibling.sort_forbidden',
                    detail: 'Grid sort must specify an allowlisted field and dir (asc|desc).',
                    httpStatusOverride: 400,
                );
            }
        }

        if (array_key_exists('cursor', $decoded)) {
            $cursor = $decoded['cursor'];
            if (! is_string($cursor) || $cursor === '' || strlen($cursor) > 512 || preg_match('/[\r\n\0]/', $cursor) === 1) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'sibling.cursor_invalid',
                    detail: 'Grid cursor must be an opaque non-empty string up to 512 chars.',
                    httpStatusOverride: 400,
                );
            }
        }

        return [
            'canonical_body' => $canonical,
            'deal_uuid' => $dealUuid,
            'invoice_id' => null,
            'snapshot' => $snapshot,
        ];
    }

    /**
     * @param array<array-key, mixed> $decoded
     * @return array{canonical_body: string, deal_uuid: string, invoice_id: string, snapshot: string}
     */
    private static function validateFormPreviewBody(array $decoded, string $canonical, ?string $expectedSnapshot): array
    {
        foreach (array_keys($decoded) as $key) {
            if (! is_string($key) || ! in_array($key, self::ALLOWED_PREVIEW_BODY_KEYS, true)) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'sibling.request_field_forbidden',
                    detail: sprintf('Field "%s" is not allowed in invoice.form_preview request.', (string) $key),
                    httpStatusOverride: 400,
                );
            }
        }

        $dealUuid = self::requireUuidV7($decoded['dealUuid'] ?? null, 'dealUuid');
        $invoiceId = self::requireInvoiceId($decoded['invoiceId'] ?? null);
        $snapshot = self::requireSnapshot($decoded['snapshot'] ?? null, $expectedSnapshot);

        if (array_key_exists('fields', $decoded)) {
            if (! is_array($decoded['fields']) || ! array_is_list($decoded['fields'])) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'sibling.request_field_forbidden',
                    detail: 'Preview fields must be a list of allowlisted read-only field names.',
                    httpStatusOverride: 400,
                );
            }
            foreach ($decoded['fields'] as $field) {
                if (! is_string($field) || ! in_array($field, self::ALLOWED_INVOICE_FIELDS, true)) {
                    throw new DomainProblem(
                        category: ProblemCategory::Validation,
                        errorCode: 'sibling.request_field_forbidden',
                        detail: 'Preview requested a non-allowlisted or foreign field.',
                        httpStatusOverride: 400,
                    );
                }
            }
        }

        return [
            'canonical_body' => $canonical,
            'deal_uuid' => $dealUuid,
            'invoice_id' => $invoiceId,
            'snapshot' => $snapshot,
        ];
    }

    /**
     * @param array<array-key, mixed> $node
     */
    private static function assertNoForbiddenCommandKeys(array $node): void
    {
        foreach ($node as $key => $value) {
            $lowerKey = strtolower((string) $key);
            if (in_array($lowerKey, self::FORBIDDEN_COMMAND_KEYS, true)) {
                throw new DomainProblem(
                    category: ProblemCategory::Authorization,
                    errorCode: 'sibling.f1_command_forbidden',
                    detail: sprintf('Command/edit/session key "%s" is forbidden in F1 read-only profile.', (string) $key),
                    httpStatusOverride: 403,
                );
            }
            if ($value === 'ledger.manual_memo') {
                throw new DomainProblem(
                    category: ProblemCategory::Authorization,
                    errorCode: 'sibling.f1_command_forbidden',
                    detail: 'Manual ledger operations are forbidden in F1 read-only profile.',
                    httpStatusOverride: 403,
                );
            }
            if (is_array($value)) {
                self::assertNoForbiddenCommandKeys($value);
            }
        }
    }

    /**
     * @param array<array-key, mixed> $node
     */
    private static function assertSafeResponsePayload(array $node): void
    {
        $isList = array_is_list($node);
        foreach ($node as $key => $value) {
            if (! $isList) {
                $keyStr = (string) $key;
                if (! in_array($keyStr, self::ALLOWED_RESPONSE_ENVELOPE_KEYS, true)) {
                    throw new DomainProblem(
                        category: ProblemCategory::Unavailable,
                        errorCode: 'sibling.response_foreign_field',
                        detail: sprintf('Response contains undeclared foreign field "%s".', $keyStr),
                        httpStatusOverride: 502,
                    );
                }

                if ($keyStr === 'allowedActions' && is_array($value)) {
                    foreach ($value as $act) {
                        if (! is_string($act) || ! in_array($act, self::ALLOWED_READ_ACTIONS, true)) {
                            throw new DomainProblem(
                                category: ProblemCategory::Unavailable,
                                errorCode: 'sibling.f1_command_forbidden',
                                detail: 'Response attempted to advertise a mutating action in F1 read-only profile.',
                                httpStatusOverride: 502,
                            );
                        }
                    }
                }

                if (in_array($keyStr, ['totalGross', 'paid', 'balance'], true) && is_array($value)) {
                    $minor = $value['minor'] ?? null;
                    $currency = $value['currency'] ?? null;
                    if (! is_string($minor) || preg_match('/\A-?[0-9]+\z/', $minor) !== 1 || ! is_string($currency) || preg_match('/\A[A-Z]{3}\z/', $currency) !== 1) {
                        throw new DomainProblem(
                            category: ProblemCategory::Unavailable,
                            errorCode: 'sibling.response_schema_invalid',
                            detail: sprintf('Money field "%s" must carry exact string minor units and ISO-4217 currency.', $keyStr),
                            httpStatusOverride: 502,
                        );
                    }
                }
            }

            if (is_array($value)) {
                self::assertSafeResponsePayload($value);
            }
        }
    }

    /**
     * @param array<string, mixed> $params
     * @param list<string> $expectedKeys
     */
    private static function assertExactKeys(array $params, array $expectedKeys, string $kind): void
    {
        $actualKeys = array_keys($params);
        sort($actualKeys);
        $sortedExpected = $expectedKeys;
        sort($sortedExpected);
        if ($actualKeys !== $sortedExpected) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'sibling.route_params_invalid',
                detail: sprintf('Invalid %s parameters for F1 operation.', $kind),
                httpStatusOverride: 400,
            );
        }
    }

    private static function requireUuidV7(mixed $value, string $field): string
    {
        if (! is_string($value) || preg_match('/\A'.self::UUIDV7_REGEX.'\z/', $value) !== 1) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'sibling.route_params_invalid',
                detail: sprintf('Field "%s" must be a lowercase UUIDv7.', $field),
                httpStatusOverride: 400,
            );
        }

        return $value;
    }

    private static function requireInvoiceId(mixed $value): string
    {
        if (! is_string($value) || preg_match('/\A'.self::INVOICE_ID_REGEX.'\z/', $value) !== 1) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'sibling.route_params_invalid',
                detail: 'Field "invoiceId" must match safe identifier syntax.',
                httpStatusOverride: 400,
            );
        }

        return $value;
    }

    private static function requireSnapshot(mixed $value, ?string $expectedSnapshot): string
    {
        if (! is_string($value) || trim($value) === '' || strlen($value) > 64 || preg_match('/\A[A-Za-z0-9._-]+\z/', $value) !== 1) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'sibling.request_body_invalid',
                detail: 'Field "snapshot" must be a non-empty safe version identifier.',
                httpStatusOverride: 400,
            );
        }

        if ($expectedSnapshot !== null && ! hash_equals($expectedSnapshot, $value)) {
            throw new DomainProblem(
                category: ProblemCategory::PreconditionFailed,
                errorCode: 'sibling.snapshot_stale',
                detail: 'Requested snapshot does not match the active snapshot version; reload window.',
                httpStatusOverride: 409,
            );
        }

        return $value;
    }
}
