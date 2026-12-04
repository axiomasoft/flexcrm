<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Tests\Unit;

use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Access\Contracts\FieldPolicyMode;
use FlexCrm\Modules\Access\Contracts\ResolvedFieldPolicy;
use FlexCrm\Modules\Access\Infrastructure\Fls\AntiOracleQueryAstGuard;
use FlexCrm\Modules\Access\Infrastructure\Fls\FieldPolicyEnforcer;
use FlexCrm\Modules\VerticalHost\Application\Services\ExternalPayloadFlsProjector;
use FlexCrm\Modules\VerticalHost\Domain\Entities\InstalledApp;
use FlexCrm\Modules\VerticalHost\Domain\ValueObjects\AppCode;
use FlexCrm\Modules\VerticalHost\Domain\ValueObjects\AppLifecycleState;
use FlexCrm\Modules\VerticalHost\Infrastructure\ExternalApps\ProxymaPartnerWebhookDispatcher;
use FlexCrm\Modules\VerticalHost\Presentation\SduiPayloadSanitizer;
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
    '/modules/crm/VerticalHost/src/Domain/ValueObjects/AppCode.php',
    '/modules/crm/VerticalHost/src/Domain/ValueObjects/AppLifecycleState.php',
    '/modules/crm/VerticalHost/src/Domain/Entities/InstalledApp.php',
    '/modules/crm/VerticalHost/src/Application/Services/ExternalAppSecurityPolicyEvaluator.php',
    '/modules/crm/VerticalHost/src/Application/Services/ExternalPayloadFlsProjector.php',
    '/modules/crm/VerticalHost/src/Infrastructure/ExternalApps/StandardWebhooksSigner.php',
    '/modules/crm/VerticalHost/src/Infrastructure/ExternalApps/ProxymaPartnerWebhookDispatcher.php',
    '/modules/crm/VerticalHost/src/Presentation/SduiPayloadSanitizer.php',
] as $rel) {
    if (is_file($repoRoot.$rel)) {
        require_once $repoRoot.$rel;
    }
}

final class ExternalPayloadFlsAndPiiPolicyTest extends TestCase
{
    private const string ACCOUNT_ID = '01960000-0000-7000-8000-000000000042';
    private const string ACTOR_ID = '01960000-0000-7000-8000-000000000777';

    #[Test]
    public function projectsFlsAndAllowsCertifiedDpaSiblingWhileRedactingUntrustedPartnerPii(): void
    {
        $now = new DateTimeImmutable('2026-12-04T10:00:00Z', new DateTimeZone('UTC'));
        $enforcer = new FieldPolicyEnforcer(new AntiOracleQueryAstGuard());
        $projector = new ExternalPayloadFlsProjector($enforcer);

        $fieldPolicy = ResolvedFieldPolicy::fromRules([
            'deal_id' => ['mode' => FieldPolicyMode::ReadOnly],
            'company_inn' => ['mode' => FieldPolicyMode::ReadOnly],
            'internal_margin_minor' => ['mode' => FieldPolicyMode::Hidden],
            'fio' => ['mode' => FieldPolicyMode::ReadOnly],
            'phone' => ['mode' => FieldPolicyMode::Masked, 'mask' => 'phone_last4'],
            'phones' => ['mode' => FieldPolicyMode::Masked, 'mask' => 'phone_last4'],
            'email' => ['mode' => FieldPolicyMode::ReadOnly],
            'inn_12' => ['mode' => FieldPolicyMode::ReadOnly],
            'snils' => ['mode' => FieldPolicyMode::ReadOnly],
            'custom_contact_note' => ['mode' => FieldPolicyMode::ReadOnly],
        ]);

        $rawPayload = [
            'event_type' => 'deal.updated',
            'internal_margin_minor' => 980000,
            'secret_tags' => ['classified'],
            'empty_secret' => [],
            'phones' => ['+79991234567'],
            'meta' => [
                'internal_margin_minor' => 777000,
                'phone' => '+79990001122',
                'secret_tags' => ['classified'],
                'empty_secret' => [],
            ],
            'data' => [
                'deal_id' => '01960000-0000-7000-8000-000000005555',
                'company_inn' => '7707083893',
                'internal_margin_minor' => 980000,
                'fio' => 'Иванов Пётр Сергеевич',
                'phone' => '+79991234567',
                'phones' => ['+79991234567'],
                'email' => 'ivanov@personal-mail.ru',
                'inn_12' => '770712345678',
                'snils' => '112-233-445 95',
                'custom_contact_note' => 'Паспорт 4510 123456',
                'secret_tags' => ['classified'],
                'empty_secret' => [],
                'nested_details' => [
                    'internal_margin_minor' => 333000,
                    'phone' => '+79998887766',
                ],
            ],
        ];

        $siblingApp = $this->makeApp('aifina', 'first_party_sibling', 'certified_ru_processor_dpa', $now);
        $partnerApp = $this->makeApp('partner_diadoc', 'verified_partner', 'mask_strict_152fz', $now);

        // 1. 1st-party sibling (certified_ru_processor_dpa): FLS Hidden stripped recursively, Masked masked, 152-FZ PII allowed
        $siblingOut = $projector->projectForExternalApp(
            app: $siblingApp,
            payload: $rawPayload,
            fieldPolicy: $fieldPolicy,
            piiAnnotatedFields: ['custom_contact_note'],
        );
        self::assertArrayNotHasKey('internal_margin_minor', $siblingOut);
        self::assertArrayNotHasKey('secret_tags', $siblingOut);
        self::assertArrayNotHasKey('empty_secret', $siblingOut);
        self::assertSame('***', $siblingOut['phones']);
        self::assertArrayNotHasKey('internal_margin_minor', $siblingOut['meta']);
        self::assertArrayNotHasKey('secret_tags', $siblingOut['meta']);
        self::assertArrayNotHasKey('empty_secret', $siblingOut['meta']);
        self::assertSame('***1122', $siblingOut['meta']['phone']);
        self::assertArrayNotHasKey('internal_margin_minor', $siblingOut['data']);
        self::assertArrayNotHasKey('secret_tags', $siblingOut['data']);
        self::assertArrayNotHasKey('empty_secret', $siblingOut['data']);
        self::assertSame('***', $siblingOut['data']['phones']);
        self::assertArrayNotHasKey('internal_margin_minor', $siblingOut['data']['nested_details']);
        self::assertSame('***7766', $siblingOut['data']['nested_details']['phone']);
        self::assertSame('***4567', $siblingOut['data']['phone']);
        self::assertSame('Иванов Пётр Сергеевич', $siblingOut['data']['fio']);
        self::assertSame('7707083893', $siblingOut['data']['company_inn']);
        self::assertSame('112-233-445 95', $siblingOut['data']['snils']);

        // 2. Verified partner (non-DPA): FLS Hidden stripped AND all 152-FZ PII forcibly redacted via Proxyma dispatcher
        $capturedRequest = null;
        $dispatcher = new ProxymaPartnerWebhookDispatcher(
            proxymaTransport: static function (array $req) use (&$capturedRequest): array {
                $capturedRequest = $req;

                return ['status' => 202];
            },
            flsProjector: $projector,
        );

        $nowNs = hrtime(true);
        $dispatchRes = $dispatcher->dispatch(
            app: $partnerApp,
            webhookId: 'msg_partner_1',
            destinationUrl: 'https://webhooks.partner-diadoc.ru/crm',
            allowlistedHosts: ['webhooks.partner-diadoc.ru'],
            payload: $rawPayload,
            rawSigningSecret: random_bytes(32),
            unixTimestamp: $now->getTimestamp(),
            deadlineMonotonicNs: $nowNs + 5_000_000_000,
            nowMonotonicNs: $nowNs,
            fieldPolicy: $fieldPolicy,
            piiAnnotatedFields: ['custom_contact_note'],
            resolvedIps: ['185.71.76.10'],
        );

        self::assertTrue($dispatchRes['delivered']);
        self::assertIsArray($capturedRequest);
        $body = $dispatchRes['canonical_body'];
        self::assertStringNotContainsString('internal_margin_minor', $body);
        self::assertStringNotContainsString('secret_tags', $body);
        self::assertStringNotContainsString('empty_secret', $body);
        self::assertStringNotContainsString('classified', $body);
        self::assertStringNotContainsString('+79991234567', $body);
        self::assertStringNotContainsString('Иванов Пётр Сергеевич', $body);
        self::assertStringNotContainsString('ivanov@personal-mail.ru', $body);
        self::assertStringNotContainsString('770712345678', $body);
        self::assertStringNotContainsString('112-233-445 95', $body);
        self::assertStringNotContainsString('Паспорт 4510 123456', $body);
        // Legal entity 10-digit INN remains open per ADR-N32
        self::assertStringContainsString('7707083893', $body);
        self::assertSame(ExternalPayloadFlsProjector::REDACTED_152FZ_MARKER, json_decode($body, true, 16, JSON_THROW_ON_ERROR)['data']['fio']);
    }

    #[Test]
    public function stripsHiddenFlsFieldsAndJavascriptUrisFromSduiPayload(): void
    {
        $enforcer = new FieldPolicyEnforcer(new AntiOracleQueryAstGuard());
        $sanitizer = new SduiPayloadSanitizer($enforcer);

        $fieldPolicy = ResolvedFieldPolicy::fromRules([
            'widget' => ['mode' => FieldPolicyMode::ReadOnly],
            'balance_minor' => ['mode' => FieldPolicyMode::ReadOnly],
            'company_inn' => ['mode' => FieldPolicyMode::Masked, 'mask' => 'inn_tail'],
            'secret_margin_minor' => ['mode' => FieldPolicyMode::Hidden],
            'phone' => ['mode' => FieldPolicyMode::Masked, 'mask' => 'phone_last4'],
            'phones' => ['mode' => FieldPolicyMode::Masked, 'mask' => 'phone_last4'],
            'fio' => ['mode' => FieldPolicyMode::ReadOnly],
            'component' => ['mode' => FieldPolicyMode::ReadOnly],
            'components' => ['mode' => FieldPolicyMode::ReadOnly],
            'type' => ['mode' => FieldPolicyMode::ReadOnly],
            'label' => ['mode' => FieldPolicyMode::ReadOnly],
            'href' => ['mode' => FieldPolicyMode::ReadOnly],
            'title' => ['mode' => FieldPolicyMode::ReadOnly],
            'links' => ['mode' => FieldPolicyMode::ReadOnly],
        ]);

        $partnerSdui = [
            'widget' => 'balance_card',
            'secret_margin_minor' => 88888,
            'secret_tags' => ['classified'],
            'empty_secret' => [],
            'phones' => ['+79991234567'],
            'onClick' => 'stealCookies()',
            'dangerouslySetInnerHTML' => '<img src=x onerror=alert(1)>',
            'props' => [
                'label' => 'Панель партнёра',
                'secret_margin_minor' => 77777,
                'company_inn' => '7707083893',
            ],
            'rows' => [
                [
                    'title' => 'Строка 1',
                    'secret_margin_minor' => 66666,
                ],
            ],
            'links' => [
                'https://partner.example.ru/safe',
                'javascript:alert(1)',
                "java\x00script:alert(2)",
                "java\tscript:alert(3)",
                'vbscript:msgbox(1)',
                'data:text/html,<script>alert(1)</script>',
            ],
            'data' => [
                'balance_minor' => 250000,
                'company_inn' => '7707083893',
                'secret_margin_minor' => 99999,
                'phone' => '+79995551234',
                'fio' => 'Смирнов Алексей',
                'meta' => [
                    'secret_margin_minor' => 55555,
                    'company_inn' => '7707083893',
                ],
            ],
            'components' => [
                [
                    'type' => 'button',
                    'label' => 'Открыть акт',
                    'href' => "java\x00script:alert(document.cookie)",
                    'secret_margin_minor' => 11111,
                ],
                [
                    'type' => 'iframe',
                    'url' => 'https://evil.example.com/frame',
                ],
                [
                    'type' => 'card',
                    'title' => 'Сводка партнёра',
                    'href' => 'https://partner.example.ru/docs/1',
                ],
            ],
        ];

        $sanitizedJson = $sanitizer->sanitizePartnerPayload(
            rawPayload: $partnerSdui,
            fieldPolicy: $fieldPolicy,
            piiPolicy: 'mask_strict_152fz',
            piiAnnotatedFields: ['fio'],
            trustTier: 'verified_partner',
        );

        self::assertStringNotContainsString('secret_margin_minor', $sanitizedJson);
        self::assertStringNotContainsString('secret_tags', $sanitizedJson);
        self::assertStringNotContainsString('empty_secret', $sanitizedJson);
        self::assertStringNotContainsString('classified', $sanitizedJson);
        self::assertStringNotContainsString('+79991234567', $sanitizedJson);
        self::assertStringNotContainsString('99999', $sanitizedJson);
        self::assertStringNotContainsString('88888', $sanitizedJson);
        self::assertStringNotContainsString('77777', $sanitizedJson);
        self::assertStringNotContainsString('66666', $sanitizedJson);
        self::assertStringNotContainsString('55555', $sanitizedJson);
        self::assertStringNotContainsString('11111', $sanitizedJson);
        self::assertStringNotContainsString('javascript:', $sanitizedJson);
        self::assertStringNotContainsString('vbscript:', $sanitizedJson);
        self::assertStringNotContainsString('data:text/html', $sanitizedJson);
        self::assertStringNotContainsString('onClick', $sanitizedJson);
        self::assertStringNotContainsString('dangerouslySetInnerHTML', $sanitizedJson);
        self::assertStringNotContainsString('iframe', $sanitizedJson);
        self::assertStringNotContainsString('Смирнов Алексей', $sanitizedJson);

        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($sanitizedJson, true, 32, JSON_THROW_ON_ERROR);
        self::assertSame(250000, $decoded['data']['balance_minor']);
        self::assertArrayNotHasKey('secret_tags', $decoded);
        self::assertArrayNotHasKey('empty_secret', $decoded);
        self::assertSame('***', $decoded['phones']);
        self::assertSame('***893', $decoded['data']['company_inn']);
        self::assertSame('***893', $decoded['data']['meta']['company_inn']);
        self::assertSame('***893', $decoded['props']['company_inn']);
        self::assertSame('Строка 1', $decoded['rows'][0]['title']);
        self::assertSame(['https://partner.example.ru/safe'], $decoded['links']);
        self::assertSame(ExternalPayloadFlsProjector::REDACTED_152FZ_MARKER, $decoded['data']['phone']);
        self::assertSame(ExternalPayloadFlsProjector::REDACTED_152FZ_MARKER, $decoded['data']['fio']);
        self::assertCount(2, $decoded['components']);
        self::assertArrayNotHasKey('href', $decoded['components'][0]);
        self::assertSame('https://partner.example.ru/docs/1', $decoded['components'][1]['href']);

        // Strict mode sanitize() must reject dangerous URI schemes inside list elements
        try {
            $_ = $sanitizer->sanitize([
                'widget' => 'balance_card',
                'links' => ['https://partner.example.ru/safe', 'javascript:alert(1)'],
            ]);
            self::fail('Expected vertical_host.unsafe_sdui_uri for list-element javascript: URI.');
        } catch (DomainProblem $e) {
            self::assertSame('vertical_host.unsafe_sdui_uri', $e->errorCode);
        }

        // PascalCase allowed component ('BalanceCard') survives while forbidden PascalCase/acronym/uppercase types are stripped,
        // and FLS keeps unlisted scalar lists / empty arrays stripped and Masked arrays masked.
        $pascalSanitized = $sanitizer->sanitize([
            'component' => 'BalanceCard',
            'secret_tags' => ['classified'],
            'empty_secret' => [],
            'phones' => ['+79991234567'],
            'components' => [
                ['type' => 'RawHtml', 'children' => []],
                ['type' => 'IFRAME', 'title' => 'x'],
                ['type' => 'SCRIPT', 'label' => 'x'],
                ['type' => 'RAW_HTML', 'label' => 'x'],
                ['type' => 'RAW__HTML', 'label' => 'x'],
                ['type' => 'RawHTML', 'label' => 'x'],
                ['type' => 'WebView', 'label' => 'x'],
                ['type' => 'card', 'title' => 'Safe'],
            ],
        ], $fieldPolicy);
        /** @var array<string, mixed> $pascalDecoded */
        $pascalDecoded = json_decode($pascalSanitized, true, 16, JSON_THROW_ON_ERROR);
        self::assertSame('BalanceCard', $pascalDecoded['component']);
        self::assertArrayNotHasKey('secret_tags', $pascalDecoded);
        self::assertArrayNotHasKey('empty_secret', $pascalDecoded);
        self::assertSame('***', $pascalDecoded['phones']);
        self::assertCount(1, $pascalDecoded['components']);
        self::assertSame('card', $pascalDecoded['components'][0]['type']);
        self::assertSame('Safe', $pascalDecoded['components'][0]['title']);
    }

    private function makeApp(string $slug, string $trustTier, string $piiPolicy, DateTimeImmutable $now): InstalledApp
    {
        return new InstalledApp(
            id: '01960000-0000-7000-8000-000000001111',
            accountId: self::ACCOUNT_ID,
            appCode: AppCode::fromString('vendor.'.$slug),
            slug: $slug,
            deliveryTier: 'external_app',
            trustTier: $trustTier,
            tariffSlot: 'app:'.$slug,
            companionExternalSlot: null,
            lifecycleState: AppLifecycleState::Active,
            installedVersion: '1.0.0',
            seedChecksumSha256: str_repeat('a', 64),
            manifestSnapshot: [
                'external_runtime' => [
                    'webhook_endpoint_profile' => $slug.'_profile',
                    'pii_policy' => $piiPolicy,
                ],
            ],
            installedBy: self::ACTOR_ID,
            installedAt: $now,
            updatedAt: $now,
        );
    }
}
