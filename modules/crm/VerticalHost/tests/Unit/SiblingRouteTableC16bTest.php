<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Tests\Unit;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Entitlements\EntitlementDecision;
use FlexChassis\Kernel\Entitlements\TariffGatePort;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\VerticalHost\Application\Actions\IssueSiblingLaunchTokenAction;
use FlexCrm\Modules\VerticalHost\Application\Services\SiblingSsoDelegationService;
use FlexCrm\Modules\VerticalHost\Domain\Contracts\InstalledAppRepository;
use FlexCrm\Modules\VerticalHost\Domain\Entities\AppLifecycleEvent;
use FlexCrm\Modules\VerticalHost\Domain\Entities\InstalledApp;
use FlexCrm\Modules\VerticalHost\Domain\Events\ExternalSessionRevokedV1;
use FlexCrm\Modules\VerticalHost\Domain\ValueObjects\AppCode;
use FlexCrm\Modules\VerticalHost\Domain\ValueObjects\AppLifecycleState;
use FlexCrm\Modules\VerticalHost\Infrastructure\Federation\AiFinaFederatedModule;
use FlexCrm\Modules\VerticalHost\Infrastructure\Federation\SiblingF1ReadOnlyGatewayGuard;
use FlexCrm\Modules\VerticalHost\Infrastructure\Federation\SiblingF1ReadRouteRegistry;
use FlexCrm\Modules\VerticalHost\Infrastructure\Federation\SiblingServerLaunchAdapter;
use FlexCrm\Modules\VerticalHost\Infrastructure\Security\Ed25519SiblingTokenIssuer;
use FlexCrm\Modules\VerticalHost\Infrastructure\Security\ParitoneSiblingConfirmationV1;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Sdk\ValueObjects\UuidV7 as SdkUuidV7;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class SiblingRouteTableC16bTest extends TestCase
{
    private const int BASE_UNIX = 1_800_000_000;
    private const string ACCOUNT_ID = '01963a80-7c10-7000-8000-112233445566';
    private const string COMPANY_A = '01963a80-7c10-7000-8000-aabbccddeeff';
    private const string COMPANY_B = '01963a80-7c10-7000-8000-aabbccddeefe';
    private const string ACTOR_ID = '01963a80-7c10-7000-8000-998877665544';
    private const string ROLE_ID = '01963a80-7c10-7000-8000-000000000010';
    private const string DEAL_D = '01963a80-7c10-7000-8000-0000000000da';
    private const string DEAL_HIDDEN = '01963a80-7c10-7000-8000-0000000000db';
    private const string INVOICE_B = 'doc_01963a807c1070008000000000000184';
    private const string APP_ID = '01960000-0000-7000-8000-000000000333';
    private const string INSTALLATION_ID = 'flex_inst_cloud_01';
    private const string SEAT_ID = '01960000-0000-7000-8000-000000008812';
    private const string POOL_ID = '01960000-0000-7000-8000-000000005099';
    private const string ORIGIN = 'https://crm.example.test';
    private const string HOST = 'crm.example.test';
    private const string CSRF = 'csrf-c16b-valid-token';
    private const string SESSION_ID = 'crm-sess-c16b-active';
    private const string TRACEPARENT = '00-0123456789abcdef0123456789abcdef-0123456789abcdef-01';

    #[Test]
    public function closedRouteTableMatchesAifinaOperationsAndBuildsServerSideTargets(): void
    {
        $routes = SiblingF1ReadRouteRegistry::all();
        self::assertCount(6, $routes);

        $pairs = [];
        foreach ($routes as $route) {
            $pairs[$route['operation']] = [$route['method'], $route['template'], $route['accept']];
        }
        self::assertSame([
            'deals.invoices.list' => ['GET', '/api/v1/seams/sibling/deals/{dealUuid}/invoices', 'application/json'],
            'deals.invoices.get' => ['GET', '/api/v1/seams/sibling/deals/{dealUuid}/invoices/{invoiceId}', 'application/json'],
            'deals.invoices.pdf' => ['GET', '/api/v1/seams/sibling/deals/{dealUuid}/invoices/{invoiceId}/pdf', 'application/pdf'],
            'screens.invoice' => ['GET', '/api/v1/seams/sibling/screens/invoice', 'application/json'],
            'invoice.grid_window' => ['POST', '/api/v1/seams/sibling/invoice/grid-window', 'application/json'],
            'invoice.form_preview' => ['POST', '/api/v1/seams/sibling/invoice/form-preview', 'application/json'],
        ], $pairs);

        // Server-side canonical target construction (sorted RFC 3986 query string).
        $built = SiblingF1ReadRouteRegistry::buildServerTarget(
            'deals.invoices.list',
            ['dealUuid' => self::DEAL_D],
            ['limit' => 50, 'cursor' => 'cur_01'],
        );
        self::assertSame('/api/v1/seams/sibling/deals/'.self::DEAL_D.'/invoices?cursor=cur_01&limit=50', $built['target']);

        // Reject arbitrary operations, unknown query params, limit > 50, non-UUIDv7 dealUuid.
        $invalidTargets = [
            'unknown_op' => fn (): array => SiblingF1ReadRouteRegistry::buildServerTarget('deals.invoices.create', ['dealUuid' => self::DEAL_D]),
            'arbitrary_url_op' => fn (): array => SiblingF1ReadRouteRegistry::buildServerTarget('https://evil.example/invoices'),
            'mcp_op' => fn (): array => SiblingF1ReadRouteRegistry::buildServerTarget('mcp.v1'),
            'limit_51' => fn (): array => SiblingF1ReadRouteRegistry::buildServerTarget('deals.invoices.list', ['dealUuid' => self::DEAL_D], ['limit' => 51]),
            'limit_0' => fn (): array => SiblingF1ReadRouteRegistry::buildServerTarget('deals.invoices.list', ['dealUuid' => self::DEAL_D], ['limit' => 0]),
            'unknown_query_param' => fn (): array => SiblingF1ReadRouteRegistry::buildServerTarget('deals.invoices.list', ['dealUuid' => self::DEAL_D], ['filter' => 'x']),
            'uuidv4_rejected' => fn (): array => SiblingF1ReadRouteRegistry::buildServerTarget('deals.invoices.list', ['dealUuid' => '01963a80-7c10-4000-8000-0000000000da']),
            'extra_path_param' => fn (): array => SiblingF1ReadRouteRegistry::buildServerTarget('screens.invoice', ['url' => 'https://evil.example']),
        ];
        foreach ($invalidTargets as $label => $fn) {
            try {
                $_ = $fn();
                self::fail(sprintf('Expected invalid target "%s" to be rejected.', $label));
            } catch (DomainProblem $e) {
                self::assertContains($e->httpStatus(), [400, 403], sprintf('Unexpected status for "%s".', $label));
            }
        }
    }

    #[Test]
    public function z260AndZ264EnforceDealAccessContentTypeSchemaAntiCommandAndLateResponseDiscard(): void
    {
        $now = new DateTimeImmutable('@'.self::BASE_UNIX);
        $now = $now->setTimezone(new DateTimeZone('UTC'));
        $clock = static function () use (&$now): DateTimeImmutable {
            return $now;
        };

        $live = [
            'active_company_id' => self::COMPANY_A,
            'active_role_id' => self::ROLE_ID,
            'installed_app_id' => self::APP_ID,
            'app_seat_allocation_id' => self::SEAT_ID,
            'seat_expires_at' => gmdate('Y-m-d\TH:i:s\Z', self::BASE_UNIX + 3600),
            'assignment_version' => 7,
            'app_grant_epoch' => 1,
            'rev_epoch' => 1,
            'policy_epoch' => 4,
            'role_epoch' => 2,
            'app_seat_epoch' => 6,
            'aifina_policy_epoch' => 7,
            'mapping_version' => 3,
        ];

        $c15Calls = 0;
        $transportCalls = 0;
        /** @var list<array<string, scalar|null>> $auditLogs */
        $auditLogs = [];
        $transportHandler = static function (string $method, string $target): array {
            return ['status' => 200, 'headers' => ['Content-Type' => 'application/json'], 'body' => '{}'];
        };

        $adapter = $this->makeAdapter($now, $clock, $live, $c15Calls, $transportCalls, $auditLogs, $transportHandler);
        $ctx = $this->makeContext();
        $opened = $adapter->openServerContext($ctx, 'aifina_deal_postings_tab', 'sales.deal:'.self::DEAL_D);
        $handle = $opened['context_handle'];
        $c15Calls = 0;
        $transportCalls = 0;

        // 1. All 6 allowed pairs succeed with exact Content-Type & validated payloads.
        // 1a. screens.invoice (aifina.ui/v2)
        $transportHandler = static fn (string $m, string $t): array => [
            'status' => 200,
            'headers' => ['Content-Type' => 'application/json; charset=utf-8'],
            'body' => '{"schema":"aifina.ui/v2","catalogVersion":"2.4","fields":["invoiceId","number","date","status","totalGross","paid","balance","version"]}',
        ];
        $screen = $adapter->executeF1RouteOperation($handle, $ctx, 'screens.invoice', $this->getHeaders(), self::SESSION_ID, self::CSRF, installationId: self::INSTALLATION_ID);
        self::assertSame('screens.invoice', $screen['operation']);
        self::assertSame('application/json', $screen['content_type']);
        self::assertSame('aifina.ui/v2', $screen['response_schema']);

        // 1b. invoice.grid_window (POST, allowlisted filter & sort, limit 50, snapshot r12)
        $transportHandler = static fn (string $m, string $t): array => [
            'status' => 200,
            'headers' => ['Content-Type' => 'application/json'],
            'body' => json_encode([
                'dealUuid' => self::DEAL_D,
                'orgId' => 'org_a',
                'role' => 'accountant',
                'snapshot' => 'r12',
                'rows' => [[
                    'invoiceId' => self::INVOICE_B,
                    'number' => '184',
                    'date' => '2026-12-16',
                    'totalGross' => ['minor' => '250000', 'currency' => 'RUB'],
                    'paid' => ['minor' => '0', 'currency' => 'RUB'],
                    'balance' => ['minor' => '250000', 'currency' => 'RUB'],
                    'version' => 'v1',
                ]],
                'nextCursor' => null,
            ], JSON_THROW_ON_ERROR),
        ];
        $grid = $adapter->executeF1RouteOperation(
            contextHandle: $handle,
            ctx: $ctx,
            operation: 'invoice.grid_window',
            headers: $this->postHeaders(),
            sessionId: self::SESSION_ID,
            expectedCsrfToken: self::CSRF,
            rawBody: '{"dealUuid":"'.self::DEAL_D.'","snapshot":"r12","filter":{"status":"issued"},"sort":{"field":"date","dir":"desc"},"limit":50}',
            installationId: self::INSTALLATION_ID,
            expectedSnapshot: 'r12',
            expectedOrgId: 'org_a',
            expectedRole: 'accountant',
        );
        self::assertSame('invoice.grid_window', $grid['operation']);
        self::assertSame('/api/v1/seams/sibling/invoice/grid-window', $grid['target']);
        self::assertSame('250000', $grid['data']['rows'][0]['balance']['minor'] ?? null);

        // 1c. invoice.form_preview (POST, single invoice B, read-only fields)
        $transportHandler = static fn (string $m, string $t): array => [
            'status' => 200,
            'headers' => ['Content-Type' => 'application/json'],
            'body' => json_encode([
                'dealUuid' => self::DEAL_D,
                'orgId' => 'org_a',
                'role' => 'accountant',
                'snapshot' => 'r12',
                'invoiceId' => self::INVOICE_B,
                'number' => '184',
                'date' => '2026-12-16',
                'totalGross' => ['minor' => '250000', 'currency' => 'RUB'],
                'paid' => ['minor' => '0', 'currency' => 'RUB'],
                'balance' => ['minor' => '250000', 'currency' => 'RUB'],
                'version' => 'v1',
                'allowedActions' => ['view', 'pdf'],
            ], JSON_THROW_ON_ERROR),
        ];
        $preview = $adapter->executeF1RouteOperation(
            contextHandle: $handle,
            ctx: $ctx,
            operation: 'invoice.form_preview',
            headers: $this->postHeaders(),
            sessionId: self::SESSION_ID,
            expectedCsrfToken: self::CSRF,
            rawBody: '{"dealUuid":"'.self::DEAL_D.'","invoiceId":"'.self::INVOICE_B.'","snapshot":"r12","fields":["invoiceId","number","balance"]}',
            installationId: self::INSTALLATION_ID,
            expectedSnapshot: 'r12',
            expectedOrgId: 'org_a',
            expectedRole: 'accountant',
        );
        self::assertSame('invoice.form_preview', $preview['operation']);
        self::assertSame(self::INVOICE_B, $preview['data']['invoiceId'] ?? null);

        // 1d. deals.invoices.pdf (GET, exact application/pdf)
        $transportHandler = static fn (string $m, string $t): array => [
            'status' => 200,
            'headers' => ['Content-Type' => 'application/pdf'],
            'body' => '%PDF-1.7 synthetic',
        ];
        $pdf = $adapter->executeF1RouteOperation(
            contextHandle: $handle,
            ctx: $ctx,
            operation: 'deals.invoices.pdf',
            headers: $this->getHeaders(),
            sessionId: self::SESSION_ID,
            expectedCsrfToken: self::CSRF,
            pathParams: ['dealUuid' => self::DEAL_D, 'invoiceId' => self::INVOICE_B],
            installationId: self::INSTALLATION_ID,
        );
        self::assertSame('deals.invoices.pdf', $pdf['operation']);
        self::assertSame('application/pdf', $pdf['content_type']);
        self::assertNull($pdf['data']);

        // 2. Hidden deal D rejected BEFORE calling C15 or transport (uniform 404 anti-oracle).
        $beforeDeniedC15 = $c15Calls;
        $beforeDeniedTx = $transportCalls;
        try {
            $_ = $adapter->executeF1RouteOperation(
                $handle,
                $ctx,
                'deals.invoices.list',
                $this->getHeaders(),
                self::SESSION_ID,
                self::CSRF,
                pathParams: ['dealUuid' => self::DEAL_HIDDEN],
                installationId: self::INSTALLATION_ID,
            );
            self::fail('Hidden deal D must fail closed with 404 before C15.');
        } catch (DomainProblem $e) {
            self::assertSame(404, $e->httpStatus());
            self::assertSame('sibling.deal_not_found', $e->errorCode);
        }

        // Hidden deal inside POST grid-window body also rejected BEFORE C15.
        try {
            $_ = $adapter->executeF1RouteOperation(
                $handle,
                $ctx,
                'invoice.grid_window',
                $this->postHeaders(),
                self::SESSION_ID,
                self::CSRF,
                rawBody: '{"dealUuid":"'.self::DEAL_HIDDEN.'","snapshot":"r12","limit":50}',
                installationId: self::INSTALLATION_ID,
                expectedSnapshot: 'r12',
            );
            self::fail('Hidden deal inside grid-window POST must fail closed with 404 before C15.');
        } catch (DomainProblem $e) {
            self::assertSame(404, $e->httpStatus());
            self::assertSame('sibling.deal_not_found', $e->errorCode);
        }

        // 3. Request body validation rejections BEFORE C15 (Z264 + S02).
        $badBodies = [
            'non_empty_get_body' => ['deals.invoices.list', ['dealUuid' => self::DEAL_D], $this->getHeaders(), '{"x":1}', 400, 'sibling.request_body_forbidden'],
            'duplicate_json_key' => ['invoice.grid_window', [], $this->postHeaders(), '{"dealUuid":"'.self::DEAL_D.'","snapshot":"r12","snapshot":"r11"}', 400, 'sibling.request_body_invalid'],
            'command_key_edit' => ['invoice.form_preview', [], $this->postHeaders(), '{"dealUuid":"'.self::DEAL_D.'","invoiceId":"'.self::INVOICE_B.'","snapshot":"r12","edit":{"amount":1}}', 403, 'sibling.f1_command_forbidden'],
            'command_manual_memo' => ['invoice.form_preview', [], $this->postHeaders(), '{"dealUuid":"'.self::DEAL_D.'","invoiceId":"'.self::INVOICE_B.'","snapshot":"r12","fields":["ledger.manual_memo"]}', 403, 'sibling.f1_command_forbidden'],
            'form_session_id' => ['invoice.form_preview', [], $this->postHeaders(), '{"dealUuid":"'.self::DEAL_D.'","invoiceId":"'.self::INVOICE_B.'","snapshot":"r12","formSessionId":"fs_1"}', 403, 'sibling.f1_command_forbidden'],
            'stale_snapshot' => ['invoice.grid_window', [], $this->postHeaders(), '{"dealUuid":"'.self::DEAL_D.'","snapshot":"r11","limit":50}', 409, 'sibling.snapshot_stale'],
            'forbidden_filter' => ['invoice.grid_window', [], $this->postHeaders(), '{"dealUuid":"'.self::DEAL_D.'","snapshot":"r12","filter":{"secretTaxId":"123"}}', 400, 'sibling.filter_forbidden'],
            'forbidden_sort_dir' => ['invoice.grid_window', [], $this->postHeaders(), '{"dealUuid":"'.self::DEAL_D.'","snapshot":"r12","sort":{"field":"date","dir":"drop"}}', 400, 'sibling.sort_forbidden'],
            'limit_over_50' => ['invoice.grid_window', [], $this->postHeaders(), '{"dealUuid":"'.self::DEAL_D.'","snapshot":"r12","limit":51}', 400, 'sibling.limit_out_of_bounds'],
            'float_rejected' => ['invoice.grid_window', [], $this->postHeaders(), '{"dealUuid":"'.self::DEAL_D.'","snapshot":"r12","limit":1.5}', 400, 'sibling.request_body_invalid'],
            'foreign_preview_field' => ['invoice.form_preview', [], $this->postHeaders(), '{"dealUuid":"'.self::DEAL_D.'","invoiceId":"'.self::INVOICE_B.'","snapshot":"r12","fields":["vaultUri"]}', 400, 'sibling.request_field_forbidden'],
        ];
        foreach ($badBodies as $label => [$op, $params, $hdrs, $body, $expStatus, $expCode]) {
            try {
                $_ = $adapter->executeF1RouteOperation($handle, $ctx, $op, $hdrs, self::SESSION_ID, self::CSRF, pathParams: $params, rawBody: $body, installationId: self::INSTALLATION_ID, expectedSnapshot: 'r12');
                self::fail(sprintf('Bad body case "%s" unexpectedly passed.', $label));
            } catch (DomainProblem $e) {
                self::assertSame($expStatus, $e->httpStatus(), sprintf('Case "%s" status mismatch (%s).', $label, $e->errorCode));
                self::assertSame($expCode, $e->errorCode, sprintf('Case "%s" code mismatch.', $label));
            }
        }
        self::assertSame($beforeDeniedC15, $c15Calls, 'Denied C16b requests must trigger zero C15 calls.');
        self::assertSame($beforeDeniedTx, $transportCalls, 'Denied C16b requests must trigger zero transport calls.');

        // 4. Response contract & Z264 rejections (wrong Content-Type, unsupported schema, manual_memo, foreign field, stale snapshot).
        /** @var array<string, array{string, array<string, string>, string, array<string, string>, string, int, string}> $badResponses */
        $badResponses = [
            'pdf_returns_json' => ['deals.invoices.pdf', ['dealUuid' => self::DEAL_D, 'invoiceId' => self::INVOICE_B], '', ['Content-Type' => 'application/json'], '{"ok":true}', 502, 'sibling.response_type_mismatch'],
            'missing_content_type' => ['screens.invoice', [], '', [], '{"schema":"aifina.ui/v2"}', 502, 'sibling.response_type_mismatch'],
            'unsupported_schema' => ['screens.invoice', [], '', ['Content-Type' => 'application/json'], '{"schema":"aifina.ui/v1","fields":["number"]}', 502, 'sibling.response_schema_unsupported'],
            'manual_memo_in_screen' => ['screens.invoice', [], '', ['Content-Type' => 'application/json'], '{"schema":"aifina.ui/v2","commands":["ledger.manual_memo"]}', 403, 'sibling.f1_command_forbidden'],
            'foreign_field_in_preview' => ['invoice.form_preview', [], '{"dealUuid":"'.self::DEAL_D.'","invoiceId":"'.self::INVOICE_B.'","snapshot":"r12"}', ['Content-Type' => 'application/json'], '{"dealUuid":"'.self::DEAL_D.'","snapshot":"r12","vaultUri":"vault://secret"}', 502, 'sibling.response_foreign_field'],
            'mutating_action_advertised' => ['invoice.form_preview', [], '{"dealUuid":"'.self::DEAL_D.'","invoiceId":"'.self::INVOICE_B.'","snapshot":"r12"}', ['Content-Type' => 'application/json'], '{"dealUuid":"'.self::DEAL_D.'","snapshot":"r12","allowedActions":["view","post"]}', 502, 'sibling.f1_command_forbidden'],
            'float_money_in_row' => ['invoice.form_preview', [], '{"dealUuid":"'.self::DEAL_D.'","invoiceId":"'.self::INVOICE_B.'","snapshot":"r12"}', ['Content-Type' => 'application/json'], '{"dealUuid":"'.self::DEAL_D.'","snapshot":"r12","balance":{"minor":2500.5,"currency":"RUB"}}', 502, 'sibling.response_schema_invalid'],
            'stale_snapshot_response' => ['invoice.form_preview', [], '{"dealUuid":"'.self::DEAL_D.'","invoiceId":"'.self::INVOICE_B.'","snapshot":"r12"}', ['Content-Type' => 'application/json'], '{"dealUuid":"'.self::DEAL_D.'","snapshot":"r11","invoiceId":"'.self::INVOICE_B.'"}', 409, 'sibling.snapshot_stale'],
            'wrong_deal_in_response' => ['invoice.form_preview', [], '{"dealUuid":"'.self::DEAL_D.'","invoiceId":"'.self::INVOICE_B.'","snapshot":"r12"}', ['Content-Type' => 'application/json'], '{"dealUuid":"'.self::DEAL_HIDDEN.'","snapshot":"r12","invoiceId":"'.self::INVOICE_B.'"}', 409, 'sibling.response_scope_changed'],
        ];
        foreach ($badResponses as $label => [$op, $params, $reqBody, $respHeaders, $respBody, $expStatus, $expCode]) {
            $transportHandler = static fn (string $m, string $t): array => ['status' => 200, 'headers' => $respHeaders, 'body' => $respBody];
            $hdrs = $reqBody === '' ? $this->getHeaders() : $this->postHeaders();
            try {
                $_ = $adapter->executeF1RouteOperation($handle, $ctx, $op, $hdrs, self::SESSION_ID, self::CSRF, pathParams: $params, rawBody: $reqBody, installationId: self::INSTALLATION_ID, expectedSnapshot: 'r12');
                self::fail(sprintf('Bad response case "%s" unexpectedly passed.', $label));
            } catch (DomainProblem $e) {
                self::assertSame($expStatus, $e->httpStatus(), sprintf('Case "%s" status mismatch (%s).', $label, $e->errorCode));
                self::assertSame($expCode, $e->errorCode, sprintf('Case "%s" code mismatch.', $label));
            }
        }

        // 5. Late response discard: scope switches to company B mid-flight -> response discarded with 409 and context closed.
        $transportHandler = static function () use (&$live): array {
            $live['active_company_id'] = self::COMPANY_B;

            return [
                'status' => 200,
                'headers' => ['Content-Type' => 'application/json'],
                'body' => '{"dealUuid":"'.self::DEAL_D.'","snapshot":"r12","invoiceId":"'.self::INVOICE_B.'","number":"184"}',
            ];
        };
        try {
            $_ = $adapter->executeF1RouteOperation(
                $handle,
                $ctx,
                'invoice.form_preview',
                $this->postHeaders(),
                self::SESSION_ID,
                self::CSRF,
                rawBody: '{"dealUuid":"'.self::DEAL_D.'","invoiceId":"'.self::INVOICE_B.'","snapshot":"r12"}',
                installationId: self::INSTALLATION_ID,
                expectedSnapshot: 'r12',
            );
            self::fail('Late response after scope change must be discarded with 409.');
        } catch (DomainProblem $e) {
            self::assertSame(409, $e->httpStatus());
            self::assertSame('sibling.response_scope_changed', $e->errorCode);
        }
        self::assertSame(0, $adapter->activeContextCount(), 'Context must be closed after mid-flight scope change.');

        // 6. Audit logs record refusal codes WITHOUT request/response content, invoice numbers, or amounts.
        $serialized = json_encode($auditLogs, JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('vault://secret', $serialized);
        self::assertStringNotContainsString('250000', $serialized);
        self::assertStringNotContainsString('secretTaxId', $serialized);
        self::assertStringNotContainsString(self::CSRF, $serialized);
        self::assertStringNotContainsString(self::SESSION_ID, $serialized);

        // 7. After rollback (disabled) and re-admission in clean company A scope, invoice B returns same version v1.
        $live['active_company_id'] = self::COMPANY_A;
        $adapter->setF1DelegatedReadEnabled(false);
        $openedReload = $adapter->openServerContext($ctx, 'aifina_deal_postings_tab', 'sales.deal:'.self::DEAL_D);
        $transportHandler = static fn (): array => [
            'status' => 200,
            'headers' => ['Content-Type' => 'application/json'],
            'body' => '{"dealUuid":"'.self::DEAL_D.'","snapshot":"r12","invoiceId":"'.self::INVOICE_B.'","version":"v1","number":"184"}',
        ];
        try {
            $_ = $adapter->executeF1RouteOperation($openedReload['context_handle'], $ctx, 'invoice.form_preview', $this->postHeaders(), self::SESSION_ID, self::CSRF, rawBody: '{"dealUuid":"'.self::DEAL_D.'","invoiceId":"'.self::INVOICE_B.'","snapshot":"r12"}', installationId: self::INSTALLATION_ID, expectedSnapshot: 'r12');
            self::fail('Disabled F1 profile must return 503 on rollback.');
        } catch (DomainProblem $e) {
            self::assertSame(503, $e->httpStatus());
            self::assertSame('sibling.f1_profile_disabled', $e->errorCode);
        }

        $adapter->setF1DelegatedReadEnabled(true);
        $reloaded = $adapter->executeF1RouteOperation($openedReload['context_handle'], $ctx, 'invoice.form_preview', $this->postHeaders(), self::SESSION_ID, self::CSRF, rawBody: '{"dealUuid":"'.self::DEAL_D.'","invoiceId":"'.self::INVOICE_B.'","snapshot":"r12"}', installationId: self::INSTALLATION_ID, expectedSnapshot: 'r12');
        self::assertSame('v1', $reloaded['data']['version'] ?? null);
        self::assertSame('r12', $reloaded['data']['snapshot'] ?? null);
    }

    /**
     * @param array{
     *   active_company_id: string,
     *   active_role_id: string,
     *   installed_app_id: string,
     *   app_seat_allocation_id: string,
     *   seat_expires_at: string,
     *   assignment_version: int,
     *   app_grant_epoch: int,
     *   rev_epoch: int,
     *   policy_epoch: int,
     *   role_epoch: int,
     *   app_seat_epoch: int,
     *   aifina_policy_epoch: ?int,
     *   mapping_version: int
     * } $live
     * @param list<array<string, scalar|null>> $auditLogs
     * @param Closure(string, string): array{status: int, body: string, headers?: array<string, string>} $transportHandler
     */
    private function makeAdapter(
        DateTimeImmutable $now,
        Closure $clock,
        array &$live,
        int &$c15Calls,
        int &$transportCalls,
        array &$auditLogs,
        Closure &$transportHandler,
    ): SiblingServerLaunchAdapter {
        $installed = new InstalledApp(
            id: self::APP_ID,
            accountId: self::ACCOUNT_ID,
            appCode: AppCode::fromString('axiomasoft.aifina'),
            slug: 'aifina',
            deliveryTier: 'external_app',
            trustTier: 'first_party_sibling',
            tariffSlot: 'app:accounting',
            companionExternalSlot: null,
            lifecycleState: AppLifecycleState::Active,
            installedVersion: '2.4.0',
            seedChecksumSha256: str_repeat('b', 64),
            manifestSnapshot: (new AiFinaFederatedModule())->readManifestJson(),
            installedBy: '01960000-0000-7000-8000-000000000001',
            installedAt: $now,
            updatedAt: $now,
        );
        $epochs = [];
        $jtiStore = [];
        $issuer = Ed25519SiblingTokenIssuer::generateForTesting('kid_c16b');
        $sso = $this->makeSsoService($installed, $issuer, $clock, $epochs, $jtiStore);
        $launchAction = new IssueSiblingLaunchTokenAction(
            ssoService: $sso,
            seatContextResolver: static function () use (&$live): array {
                return [
                    'capabilities' => ['aifina.ledger.read'],
                    'seat_allocation_id' => $live['app_seat_allocation_id'],
                    'seat_account_id' => self::ACCOUNT_ID,
                    'seat_holder_user_id' => self::ACTOR_ID,
                    'seat_active_company_id' => $live['active_company_id'],
                    'seat_active_role_id' => $live['active_role_id'],
                    'seat_expires_at' => $live['seat_expires_at'],
                    'rev_epoch' => $live['rev_epoch'],
                    'role_epoch' => $live['role_epoch'],
                    'app_seat_epoch' => $live['app_seat_epoch'],
                    'expected_app_seat_epoch' => $live['app_seat_epoch'],
                    'expected_policy_epoch' => $live['policy_epoch'],
                    'seat_read_only_over_quota' => false,
                    'is_account_owner' => false,
                    'entitled_features' => [SiblingSsoDelegationService::FEATURE_AIFINA_FEDERATION],
                    'pool_occupancy' => [
                        'pool_id' => self::POOL_ID,
                        'owner_matches' => true,
                        'granted' => '50',
                        'used' => '1',
                        'held' => '0',
                        'active_count' => 1,
                        'available' => '49',
                        'consistent' => true,
                        'active_allocation_ids' => [$live['app_seat_allocation_id']],
                    ],
                ];
            },
            clock: $clock,
        );
        $msg3Seed = str_repeat(chr(23), 32);
        $msg3Pub = sodium_crypto_sign_publickey(sodium_crypto_sign_seed_keypair($msg3Seed));
        $codec = new ParitoneSiblingConfirmationV1();
        /** @var array<string, array{expires_at_ms: int, method: string, target: string}> $replay */
        $replay = [];

        return new SiblingServerLaunchAdapter(
            launchAction: $launchAction,
            ssoService: $sso,
            liveStateResolver: static function () use (&$live, &$c15Calls): array {
                ++$c15Calls;

                return $live;
            },
            confirmationCodec: $codec,
            f1GatewayGuard: new SiblingF1ReadOnlyGatewayGuard([self::ORIGIN], enabled: true, expectedInstallationId: self::INSTALLATION_ID, requireHostHeader: true),
            auditLogger: static function (array $row) use (&$auditLogs): void {
                $auditLogs[] = $row;
            },
            clock: $clock,
            confirmationIssuer: static fn (array $claims): string => $codec->sign($msg3Seed, 'k1', $claims),
            verifyingKeysProvider: static fn (): array => ['k1' => $msg3Pub],
            replayJournalChecker: static function (string $jti, int $nowMs, string $method, string $target) use (&$replay): void {
                ParitoneSiblingConfirmationV1::consumeJtiSingleUse($replay, $jti, $nowMs, $method, $target);
            },
            httpTransport: static function (string $method, string $target) use (&$transportCalls, &$transportHandler): array {
                ++$transportCalls;

                return ($transportHandler)($method, $target);
            },
            f1DelegatedReadEnabled: true,
            dealAccessChecker: static fn (OperationContext $ctx, string $dealUuid, string $op): bool => $dealUuid === self::DEAL_D,
        );
    }

    /**
     * @return array<string, string>
     */
    private function getHeaders(): array
    {
        return ['Origin' => self::ORIGIN, 'Host' => self::HOST, 'Sec-Fetch-Site' => 'same-origin'];
    }

    /**
     * @return array<string, string>
     */
    private function postHeaders(): array
    {
        return [...$this->getHeaders(), 'X-CSRF-Token' => self::CSRF, 'Content-Type' => 'application/json'];
    }

    /**
     * @param array<string, int> $epochs
     * @param array<string, string> $jtiStore
     */
    private function makeSsoService(
        InstalledApp $app,
        Ed25519SiblingTokenIssuer $issuer,
        Closure $clock,
        array &$epochs,
        array &$jtiStore,
    ): SiblingSsoDelegationService {
        $repo = new readonly class($app) implements InstalledAppRepository
        {
            public function __construct(private InstalledApp $app) {}
            public function findBySlug(string $accountId, string $slug): ?InstalledApp
            {
                return ($this->app->accountId === $accountId && $this->app->slug === $slug) ? $this->app : null;
            }
            public function findByAppCode(string $accountId, string $appCode): ?InstalledApp
            {
                return ($this->app->accountId === $accountId && $this->app->appCode->value === $appCode) ? $this->app : null;
            }
            public function listForAccount(string $accountId): array
            {
                return $this->app->accountId === $accountId ? [$this->app] : [];
            }
            public function save(InstalledApp $app): void {}
            public function appendLifecycleEvent(AppLifecycleEvent $event): void {}
        };

        $tariffGate = new readonly class implements TariffGatePort
        {
            public function withinRequest(Closure $work): mixed { return $work($this); }
            public function hasFeature(string $accountId, string $featureKey, bool $write = false, int $minimumEpoch = 1): bool { return true; }
            public function requireFeature(string $accountId, string $featureKey, bool $write = false, int $minimumEpoch = 1): EntitlementDecision
            {
                return new EntitlementDecision($minimumEpoch, false, null);
            }
            public function limitFor(string $accountId, string $quotaKey, bool $write = false, int $minimumEpoch = 1, bool $localEntityCap = false): ?string { return null; }
        };

        return new SiblingSsoDelegationService(
            installedApps: $repo,
            tokenIssuer: $issuer,
            tariffGate: $tariffGate,
            grantEpochReader: static function (string $key) use (&$epochs): int {
                return $epochs[$key] ?? 1;
            },
            grantEpochIncrementer: static function (string $key) use (&$epochs): int {
                $next = ($epochs[$key] ?? 1) + 1;
                $epochs[$key] = $next;

                return $next;
            },
            launchJtiStore: static function (string $key, string $nonce) use (&$jtiStore): void {
                $jtiStore[$key] = $nonce;
            },
            launchJtiAtomicConsumer: static function (string $key) use (&$jtiStore): ?string {
                if (! isset($jtiStore[$key])) {
                    return null;
                }
                $val = $jtiStore[$key];
                unset($jtiStore[$key]);

                return $val;
            },
            revocationWebhookSender: static fn (ExternalSessionRevokedV1 $ev): array => [
                'delivery_id' => 'msg_'.$ev->eventId,
                'delivered' => true,
            ],
            clock: $clock,
        );
    }

    private function makeContext(): OperationContext
    {
        return new OperationContext(
            accountId: SdkUuidV7::fromString(self::ACCOUNT_ID),
            activeCompanyId: SdkUuidV7::fromString(self::COMPANY_A),
            companyMode: 'single',
            visibleCompanyIds: [self::COMPANY_A, self::COMPANY_B],
            actorUserId: SdkUuidV7::fromString(self::ACTOR_ID),
            activeRoleId: SdkUuidV7::fromString(self::ROLE_ID),
            orgScopeLtree: 'root.a',
            licensedAppSlots: ['plan:base', 'app:accounting'],
            policyEpoch: 4,
            operationId: SdkUuidV7::fromString(UuidV7::generate()),
            idempotencyKey: 'idem-'.UuidV7::generate(),
            traceparent: self::TRACEPARENT,
            deadlineMonotonicNs: 90_000_000_000,
            channel: 'rest',
        );
    }
}
