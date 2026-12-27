<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Tests\Unit;

use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Access\Contracts\FieldPolicyMode;
use FlexCrm\Modules\Access\Contracts\ResolvedFieldPolicy;
use FlexCrm\Modules\Access\Infrastructure\Fls\AntiOracleQueryAstGuard;
use FlexCrm\Modules\Access\Infrastructure\Fls\FieldPolicyEnforcer;
use FlexCrm\Modules\VerticalHost\Infrastructure\Federation\ProxymaSiblingGateway;
use FlexCrm\Modules\VerticalHost\Presentation\SduiPayloadSanitizer;
use Illuminate\Database\ConnectionInterface;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

$repoRoot = dirname(__DIR__, 5);
foreach ([
    '/packages/kernel/src/Json/JsonObject.php',
    '/packages/kernel/src/Json/DuplicateJsonKeyException.php',
    '/packages/kernel/src/Json/StreamingJsonLexer.php',
    '/packages/kernel/src/Json/JcsCanonicalizer.php',
    '/packages/kernel/src/Problem/ProblemCategory.php',
    '/packages/kernel/src/Problem/FieldViolation.php',
    '/packages/kernel/src/Problem/DomainProblem.php',
    '/modules/crm/Access/src/Contracts/FieldPolicyMode.php',
    '/modules/crm/Access/src/Contracts/SearchFieldGuard.php',
    '/modules/crm/Access/src/Contracts/ResolvedFieldPolicy.php',
    '/modules/crm/Access/src/Contracts/FieldPolicyEnforcer.php',
    '/modules/crm/Access/src/Infrastructure/Fls/AntiOracleQueryAstGuard.php',
    '/modules/crm/Access/src/Infrastructure/Fls/FieldPolicyEnforcer.php',
    '/modules/crm/VerticalHost/src/Presentation/SduiPayloadSanitizer.php',
    '/modules/crm/VerticalHost/src/Infrastructure/Federation/ProxymaSiblingGateway.php',
] as $rel) {
    $path = $repoRoot.$rel;
    if (is_file($path)) {
        require_once $path;
    }
}

final class ProxymaCounterpartyBalanceSduiC66bTest extends TestCase
{
    private const string ACCOUNT_ID = '01960000-0000-7000-8000-000000000042';
    private const string COMPANY_ID = '01960000-0000-7000-8000-000000000201';
    private const string COUNTERPARTY_REF = 'sales.company:01960000-0000-7000-8000-000000000222';

    private function makeSanitizer(): SduiPayloadSanitizer
    {
        return new SduiPayloadSanitizer(
            new FieldPolicyEnforcer(new AntiOracleQueryAstGuard()),
            new JcsCanonicalizer(),
        );
    }

    #[Test]
    public function z306_clamps_timeout_to_1500ms_separates_rub_and_eur_and_strips_extra_and_hidden_fields(): void
    {
        $capturedRequest = null;
        $sanitizer = $this->makeSanitizer();

        // Stubbed Proxyma sibling response for Z306 (r12, 2026-12-16)
        $gateway = new ProxymaSiblingGateway(
            transport: static function (array $request) use (&$capturedRequest): array {
                $capturedRequest = $request;

                return [
                    'status' => 200,
                    'elapsed_ms' => 42,
                    'body' => [
                        'schema_version' => '2.0',
                        'component' => 'BalanceCard',
                        'onClick' => 'steal()',
                        'data' => [
                            'as_of_date' => '2026-12-16',
                            'settlement_version' => 'r12',
                            'balances' => [
                                ['currency' => 'RUB', 'open_minor' => '550000'],
                                ['currency' => 'EUR', 'open_minor' => '1200'],
                            ],
                            'hidden_internal_note' => 'confidential-note',
                            'unexpected_extra_field' => 'must-be-dropped',
                        ],
                        'children' => [
                            ['type' => 'iframe', 'src' => 'about:blank'],
                            ['type' => 'badge', 'text' => 'r12'],
                        ],
                    ],
                ];
            },
            webhookSigningSecret: 'whsec_test_secret_32_bytes_minimum',
            sduiSanitizer: $sanitizer,
        );

        $json = $gateway->fetchCounterpartyBalanceSdui(
            accountId: self::ACCOUNT_ID,
            companyId: self::COMPANY_ID,
            counterpartyCompanyRef: self::COUNTERPARTY_REF,
            fieldPolicy: ResolvedFieldPolicy::fromRules([
                'schema_version' => ['mode' => FieldPolicyMode::ReadOnly],
                'component' => ['mode' => FieldPolicyMode::ReadOnly],
                'data' => ['mode' => FieldPolicyMode::ReadOnly],
                'data.as_of_date' => ['mode' => FieldPolicyMode::ReadOnly],
                'data.settlement_version' => ['mode' => FieldPolicyMode::ReadOnly],
                'data.balances' => ['mode' => FieldPolicyMode::ReadOnly],
                'data.balances.currency' => ['mode' => FieldPolicyMode::ReadOnly],
                'data.balances.open_minor' => ['mode' => FieldPolicyMode::ReadOnly],
                'children' => ['mode' => FieldPolicyMode::ReadOnly],
                'children.type' => ['mode' => FieldPolicyMode::ReadOnly],
                'children.text' => ['mode' => FieldPolicyMode::ReadOnly],
                'hidden_internal_note' => ['mode' => FieldPolicyMode::Hidden],
            ]),
            deadlineMonotonicNs: 10_000_000_000,
            nowMonotonicNs: 5_000_000_000, // 5000ms budget MUST clamp to 1500ms
            asOfDate: '2026-12-16',
            permissionsVersion: 'policy-epoch-7',
            authorizationGuard: static fn (): array => [
                'allowed' => true,
                'permissions_version' => 'policy-epoch-7',
            ],
            requireKnownSchemaVersion: true,
            allowedDataFields: ['as_of_date', 'settlement_version', 'balances'],
        );

        self::assertIsArray($capturedRequest);
        self::assertSame(1500, $capturedRequest['timeout_ms']);
        self::assertSame('/federated/v1/sdui/counterparty-balance', $capturedRequest['path']);
        self::assertSame(ProxymaSiblingGateway::ENDPOINT_PROFILE, $capturedRequest['headers']['X-Proxyma-Profile']);
        self::assertStringContainsString('"as_of_date":"2026-12-16"', (string) $capturedRequest['body']);

        self::assertStringNotContainsString('hidden_internal_note', $json);
        self::assertStringNotContainsString('unexpected_extra_field', $json);
        self::assertStringNotContainsString('onClick', $json);
        self::assertStringNotContainsString('iframe', $json);

        $decoded = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
        self::assertSame('2.0', $decoded['schema_version']);
        self::assertSame('2026-12-16', $decoded['data']['as_of_date']);
        self::assertSame('r12', $decoded['data']['settlement_version']);
        self::assertSame([
            ['currency' => 'RUB', 'open_minor' => '550000'],
            ['currency' => 'EUR', 'open_minor' => '1200'],
        ], $decoded['data']['balances']);
    }

    #[Test]
    public function z306_rejects_response_exceeding_1500ms_timeout_without_fake_zero(): void
    {
        $ticks = [1_000_000_000, 2_650_000_000]; // 1650ms elapsed
        $tickIdx = 0;

        $gateway = new ProxymaSiblingGateway(
            transport: static fn (): array => [
                'status' => 200,
                'body' => [
                    'schema_version' => '2.0',
                    'component' => 'BalanceCard',
                    'data' => ['balances' => []],
                ],
            ],
            webhookSigningSecret: 'whsec_test_secret_32_bytes_minimum',
            sduiSanitizer: $this->makeSanitizer(),
        );

        try {
            (void) $gateway->fetchCounterpartyBalanceSdui(
                accountId: self::ACCOUNT_ID,
                companyId: self::COMPANY_ID,
                counterpartyCompanyRef: self::COUNTERPARTY_REF,
                fieldPolicy: null,
                deadlineMonotonicNs: 10_000_000_000,
                nowMonotonicNs: 5_000_000_000,
                permissionsVersion: 'policy-epoch-7',
                monotonicClockNs: static function () use (&$ticks, &$tickIdx): int {
                    return $ticks[$tickIdx++] ?? 2_650_000_000;
                },
            );
            self::fail('Expected 504 timeout error.');
        } catch (DomainProblem $e) {
            self::assertSame(504, $e->httpStatus());
            self::assertSame('vertical_host.sdui_timeout_exceeded', $e->errorCode);
            self::assertSame(1500, $e->context['timeout_ms']);
            self::assertSame(1650, $e->context['elapsed_ms']);
            self::assertSame('policy-epoch-7', $e->context['permissions_version']);
            self::assertSame(0, $e->context['effects_created']);
        }
    }

    #[Test]
    public function rejects_unknown_schema_forbidden_links_and_missing_sanitizer_with_policy(): void
    {
        $sanitizer = $this->makeSanitizer();

        // Unknown schema_version -> 422
        $unknownSchemaGw = new ProxymaSiblingGateway(
            transport: static fn (): array => [
                'status' => 200,
                'body' => ['schema_version' => '99.0', 'component' => 'BalanceCard', 'data' => []],
            ],
            webhookSigningSecret: 'whsec_test_secret_32_bytes_minimum',
            sduiSanitizer: $sanitizer,
        );
        try {
            (void) $unknownSchemaGw->fetchCounterpartyBalanceSdui(
                self::ACCOUNT_ID,
                self::COMPANY_ID,
                self::COUNTERPARTY_REF,
                null,
                5_000_000_000,
                3_000_000_000,
                permissionsVersion: 'policy-epoch-7',
                requireKnownSchemaVersion: true,
            );
            self::fail('Expected unknown schema error.');
        } catch (DomainProblem $e) {
            self::assertSame(422, $e->httpStatus());
            self::assertSame('vertical_host.unknown_sdui_schema', $e->errorCode);
            self::assertSame(0, $e->context['effects_created']);
        }

        // Forbidden external / executable links -> 422
        foreach ([
            'https://evil.example/steal',
            '//cdn.evil.example/x',
            'vault://secret/token',
            'javascript:alert(1)',
            'file:///etc/passwd',
        ] as $badUri) {
            $badLinkGw = new ProxymaSiblingGateway(
                transport: static fn (): array => [
                    'status' => 200,
                    'body' => ['schema_version' => '2.0', 'component' => 'BalanceCard', 'href' => $badUri],
                ],
                webhookSigningSecret: 'whsec_test_secret_32_bytes_minimum',
                sduiSanitizer: $sanitizer,
            );
            try {
                (void) $badLinkGw->fetchCounterpartyBalanceSdui(
                    self::ACCOUNT_ID,
                    self::COMPANY_ID,
                    self::COUNTERPARTY_REF,
                    null,
                    5_000_000_000,
                    3_000_000_000,
                    permissionsVersion: 'policy-epoch-7',
                );
                self::fail('Expected unsafe URI error for '.$badUri);
            } catch (DomainProblem $e) {
                self::assertSame(422, $e->httpStatus(), $badUri);
                self::assertSame('vertical_host.unsafe_sdui_uri', $e->errorCode, $badUri);
                self::assertSame(0, $e->context['effects_created'], $badUri);
            }
        }

        // Missing sanitizer when fieldPolicy is non-null -> fail closed 500
        $noSanitizerGw = new ProxymaSiblingGateway(
            transport: static fn (): array => ['status' => 200, 'body' => []],
            webhookSigningSecret: 'whsec_test_secret_32_bytes_minimum',
            sduiSanitizer: null,
        );
        try {
            (void) $noSanitizerGw->fetchCounterpartyBalanceSdui(
                self::ACCOUNT_ID,
                self::COMPANY_ID,
                self::COUNTERPARTY_REF,
                ResolvedFieldPolicy::fromRules(['secret' => ['mode' => FieldPolicyMode::Hidden]]),
                5_000_000_000,
                3_000_000_000,
            );
            self::fail('Expected sanitizer required error.');
        } catch (DomainProblem $e) {
            self::assertSame(500, $e->httpStatus());
            self::assertSame('vertical_host.sdui_sanitizer_required', $e->errorCode);
        }
    }

    #[Test]
    public function z311_blocks_pre_call_denial_mid_flight_revocation_and_recovers_on_readmission(): void
    {
        $calls = 0;
        $allowPre = false;
        $allowPost = true;
        $permVer = 'policy-epoch-7';
        $sanitizer = $this->makeSanitizer();

        $gateway = new ProxymaSiblingGateway(
            transport: static function () use (&$calls, &$allowPost, &$permVer): array {
                $calls++;
                if ($calls === 1) {
                    // Simulate revocation arriving while upstream response is delayed
                    $allowPost = false;
                    $permVer = 'policy-epoch-8';
                }

                return [
                    'status' => 200,
                    'body' => [
                        'schema_version' => '2.0',
                        'component' => 'BalanceCard',
                        'data' => ['balances' => [['currency' => 'RUB', 'open_minor' => '550000']]],
                    ],
                ];
            },
            webhookSigningSecret: 'whsec_test_secret_32_bytes_minimum',
            sduiSanitizer: $sanitizer,
        );

        $guardCalls = 0;
        $guard = static function () use (&$guardCalls, &$allowPre, &$allowPost, &$permVer): array {
            $guardCalls++;
            if ($guardCalls === 1) {
                return ['allowed' => $allowPre, 'permissions_version' => $permVer, 'reason_code' => 'access.missing_capability'];
            }

            return ['allowed' => $allowPost, 'permissions_version' => $permVer, 'reason_code' => 'vertical_host.sdui_access_revoked'];
        };

        // Pre-call denied -> 0 transport calls
        try {
            (void) $gateway->fetchCounterpartyBalanceSdui(
                self::ACCOUNT_ID,
                self::COMPANY_ID,
                self::COUNTERPARTY_REF,
                null,
                5_000_000_000,
                3_000_000_000,
                authorizationGuard: $guard,
            );
            self::fail('Expected pre-call 403.');
        } catch (DomainProblem $e) {
            self::assertSame(403, $e->httpStatus());
            self::assertSame('access.missing_capability', $e->errorCode);
            self::assertSame(0, $calls);
            self::assertSame(0, $e->context['effects_created']);
        }

        // Allowed pre-call, revoked mid-flight -> 403 discarding payload bytes
        $allowPre = true;
        $guardCalls = 0;
        try {
            (void) $gateway->fetchCounterpartyBalanceSdui(
                self::ACCOUNT_ID,
                self::COMPANY_ID,
                self::COUNTERPARTY_REF,
                null,
                5_000_000_000,
                3_000_000_000,
                authorizationGuard: $guard,
            );
            self::fail('Expected post-call revocation 403.');
        } catch (DomainProblem $e) {
            self::assertSame(403, $e->httpStatus());
            self::assertSame('vertical_host.sdui_access_revoked', $e->errorCode);
            self::assertSame('policy-epoch-8', $e->context['permissions_version']);
            self::assertSame(self::COUNTERPARTY_REF, $e->context['return_entity_ref']);
            self::assertSame(0, $e->context['effects_created']);
        }

        // Re-admitted -> recovers cleanly
        $allowPost = true;
        $guardCalls = 0;
        $ok = $gateway->fetchCounterpartyBalanceSdui(
            self::ACCOUNT_ID,
            self::COMPANY_ID,
            self::COUNTERPARTY_REF,
            null,
            5_000_000_000,
            3_000_000_000,
            authorizationGuard: $guard,
        );
        self::assertStringContainsString('550000', $ok);
        self::assertSame(2, $calls);
    }

    #[Test]
    public function rejects_upstream_503_invalid_date_and_open_db_transaction(): void
    {
        $sanitizer = $this->makeSanitizer();

        $gw503 = new ProxymaSiblingGateway(
            transport: static fn (): array => ['status' => 503, 'body' => []],
            webhookSigningSecret: 'whsec_test_secret_32_bytes_minimum',
            sduiSanitizer: $sanitizer,
        );
        try {
            (void) $gw503->fetchCounterpartyBalanceSdui(
                self::ACCOUNT_ID,
                self::COMPANY_ID,
                self::COUNTERPARTY_REF,
                null,
                5_000_000_000,
                3_000_000_000,
                permissionsVersion: 'policy-epoch-7',
            );
            self::fail('Expected 503 upstream error.');
        } catch (DomainProblem $e) {
            self::assertSame(503, $e->httpStatus());
            self::assertSame('vertical_host.sdui_upstream_error', $e->errorCode);
            self::assertSame(0, $e->context['effects_created']);
        }

        try {
            (void) $gw503->fetchCounterpartyBalanceSdui(
                self::ACCOUNT_ID,
                self::COMPANY_ID,
                self::COUNTERPARTY_REF,
                null,
                5_000_000_000,
                3_000_000_000,
                asOfDate: '16.12.2026',
            );
            self::fail('Expected 422 invalid date.');
        } catch (DomainProblem $e) {
            self::assertSame(422, $e->httpStatus());
            self::assertSame('vertical_host.invalid_as_of_date', $e->errorCode);
        }

        // Open DB transaction (S04)
        $dbStub = $this->createMock(ConnectionInterface::class);
        $dbStub->method('transactionLevel')->willReturn(1);
        $called = false;
        $gwInTx = new ProxymaSiblingGateway(
            transport: static function () use (&$called): array {
                $called = true;

                return ['status' => 200, 'body' => []];
            },
            webhookSigningSecret: 'whsec_test_secret_32_bytes_minimum',
            db: $dbStub,
            sduiSanitizer: $sanitizer,
        );
        try {
            (void) $gwInTx->fetchCounterpartyBalanceSdui(
                self::ACCOUNT_ID,
                self::COMPANY_ID,
                self::COUNTERPARTY_REF,
                null,
                5_000_000_000,
                3_000_000_000,
            );
            self::fail('Expected S04 error.');
        } catch (DomainProblem $e) {
            self::assertSame(500, $e->httpStatus());
            self::assertSame('vertical_host.external_io_inside_tx_forbidden', $e->errorCode);
            self::assertFalse($called);
        }
    }
}
