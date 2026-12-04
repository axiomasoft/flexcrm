<?php

declare(strict_types=1);

namespace FlexChassis\Runtime\Tests;

use FlexChassis\Runtime\Observability\OtelPiiRedactor;
use PHPUnit\Framework\TestCase;

final class OtelPiiRedactorTest extends TestCase
{
    public function testRedactsSensitiveHeadersPiiSqlBindsAndStackArgsWhilePreservingCorrelationIds(): void
    {
        $redactor = new OtelPiiRedactor();

        $uuidV7 = '0194f3a0-0001-7000-8000-000000000001';
        $traceparent = '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01';
        $validInn12 = '500100732259';
        $validInn10 = '7707083893';
        $validSnils = '112-233-445 95';

        $input = [
            'Authorization' => 'Bearer eyJhbGciOiJFZERTQSJ9.eyJzdWIiOiJ1MSJ9.c2lnbmF0dXJlMTIz',
            'Cookie' => 'session=secret-cookie-value',
            'Set-Cookie' => 'session=new-secret; HttpOnly',
            'FlexCrm-Signature' => 'v1=abcdef0123456789',
            'http.request.header.webhook-secret' => 'whsec_123456',
            'password' => 'P@ssw0rd!',
            'access_token' => 'tok_live_secret',
            'api_key' => 'key_999',
            'db_dsn' => 'pgsql:host=pgbouncer;port=6432;dbname=tenant_a;password=secret',
            'operation_id' => $uuidV7,
            'traceparent' => $traceparent,
            'delivery_id' => 'deliv_0194f3a0-0001-7000-8000-000000000099',
            'account_id' => '0194f3a0-0001-7000-8000-000000000002',
            'legal_entity_inn' => $validInn10,
            'contact' => [
                'email' => 'ivan.petrov@example.ru',
                'phone_intl' => '+7 (999) 123-45-67',
                'phone_local' => '89991234567',
                'inn_individual' => $validInn12,
                'snils' => $validSnils,
                'passport' => '4510 123456',
                'card' => '4242 4242 4242 4242',
            ],
            'summary' => sprintf(
                'Op %s trace %s for ivan@example.org tel +7 (916) 555-12-34 INN %s SNILS %s org %s',
                $uuidV7,
                $traceparent,
                $validInn12,
                $validSnils,
                $validInn10,
            ),
            'db.statement' => "SELECT * FROM contacts WHERE email = 'secret@example.ru' AND balance = 99500 AND id IN (1, 2, 3)",
            'db.binds' => ['secret@example.ru', '+79991234567', 99500],
            'db.query.parameter.1' => '500100732259',
            'exception.stacktrace' => "#0 /app/src/Auth.php(42): AuthService->verify('ivan@example.ru', '+79991234567')\n#1 /app/index.php(10): Kernel->handle('secret')",
        ];

        $sanitized = $redactor->sanitizeAttributes($input);

        // Sensitive keys redacted
        self::assertSame('[REDACTED:secret]', $sanitized['Authorization']);
        self::assertSame('[REDACTED:secret]', $sanitized['Cookie']);
        self::assertSame('[REDACTED:secret]', $sanitized['Set-Cookie']);
        self::assertSame('[REDACTED:secret]', $sanitized['FlexCrm-Signature']);
        self::assertSame('[REDACTED:secret]', $sanitized['http.request.header.webhook-secret']);
        self::assertSame('[REDACTED:secret]', $sanitized['password']);
        self::assertSame('[REDACTED:secret]', $sanitized['access_token']);
        self::assertSame('[REDACTED:secret]', $sanitized['api_key']);
        self::assertSame('[REDACTED:dsn]', $sanitized['db_dsn']);

        // Safe correlation IDs preserved verbatim
        self::assertSame($uuidV7, $sanitized['operation_id']);
        self::assertSame($traceparent, $sanitized['traceparent']);
        self::assertSame('deliv_0194f3a0-0001-7000-8000-000000000099', $sanitized['delivery_id']);
        self::assertSame('0194f3a0-0001-7000-8000-000000000002', $sanitized['account_id']);

        // 10-digit legal entity INN preserved under default permissive host policy
        self::assertSame($validInn10, $sanitized['legal_entity_inn']);

        // Nested PII redacted with deterministic markers
        self::assertIsArray($sanitized['contact']);
        self::assertSame('[REDACTED:email]', $sanitized['contact']['email']);
        self::assertSame('[REDACTED:phone]', $sanitized['contact']['phone_intl']);
        self::assertSame('[REDACTED:phone]', $sanitized['contact']['phone_local']);
        self::assertSame('[REDACTED:inn_12]', $sanitized['contact']['inn_individual']);
        self::assertSame('[REDACTED:snils]', $sanitized['contact']['snils']);
        self::assertSame('[REDACTED:passport]', $sanitized['contact']['passport']);
        self::assertSame('[REDACTED:card]', $sanitized['contact']['card']);

        // Mixed free-text preserves UUIDv7, traceparent, and legal-entity INN-10 while redacting PII
        self::assertIsString($sanitized['summary']);
        self::assertStringContainsString($uuidV7, $sanitized['summary']);
        self::assertStringContainsString($traceparent, $sanitized['summary']);
        self::assertStringContainsString($validInn10, $sanitized['summary']);
        self::assertStringContainsString('[REDACTED:email]', $sanitized['summary']);
        self::assertStringContainsString('[REDACTED:phone]', $sanitized['summary']);
        self::assertStringContainsString('[REDACTED:inn_12]', $sanitized['summary']);
        self::assertStringContainsString('[REDACTED:snils]', $sanitized['summary']);
        self::assertStringNotContainsString('ivan@example.org', $sanitized['summary']);
        self::assertStringNotContainsString($validInn12, $sanitized['summary']);
        self::assertStringNotContainsString($validSnils, $sanitized['summary']);

        // SQL literals and bind parameters redacted
        self::assertIsString($sanitized['db.statement']);
        self::assertStringNotContainsString('secret@example.ru', $sanitized['db.statement']);
        self::assertStringNotContainsString('99500', $sanitized['db.statement']);
        self::assertStringContainsString('[REDACTED:sql_literal]', $sanitized['db.statement']);
        self::assertStringContainsString('[REDACTED:sql_bind]', $sanitized['db.statement']);
        self::assertSame(['[REDACTED:sql_bind]', '[REDACTED:sql_bind]', '[REDACTED:sql_bind]'], $sanitized['db.binds']);
        self::assertSame('[REDACTED:sql_bind]', $sanitized['db.query.parameter.1']);

        // Stack-trace arguments stripped
        self::assertIsString($sanitized['exception.stacktrace']);
        self::assertStringContainsString('AuthService->verify([REDACTED:trace_args])', $sanitized['exception.stacktrace']);
        self::assertStringContainsString('Kernel->handle([REDACTED:trace_args])', $sanitized['exception.stacktrace']);
        self::assertStringNotContainsString('ivan@example.ru', $sanitized['exception.stacktrace']);
        self::assertStringNotContainsString('+79991234567', $sanitized['exception.stacktrace']);
    }

    public function testChecksumVerificationAvoidsFalsePositivesAndRespectsHostPolicyInjection(): void
    {
        $defaultRedactor = new OtelPiiRedactor();

        self::assertTrue(OtelPiiRedactor::isValidTaxId12('500100732259'));
        self::assertFalse(OtelPiiRedactor::isValidTaxId12('500100732250'));
        self::assertTrue(OtelPiiRedactor::isValidTaxId10('7707083893'));
        self::assertFalse(OtelPiiRedactor::isValidTaxId10('7707083890'));
        self::assertTrue(OtelPiiRedactor::isValidSocialId11('11223344595'));
        self::assertFalse(OtelPiiRedactor::isValidSocialId11('11223344500'));
        self::assertTrue(OtelPiiRedactor::isValidLuhn('4242424242424242'));
        self::assertFalse(OtelPiiRedactor::isValidLuhn('4242424242424241'));

        $nonPii = $defaultRedactor->sanitizeAttributes([
            'bad_inn12' => 'ref 500100732250',
            'bad_snils' => 'code 112-233-445 00',
            'bad_card' => 'order 4242 4242 4242 4241',
            'legal_inn10' => '7707083893',
        ]);

        self::assertSame('ref 500100732250', $nonPii['bad_inn12']);
        self::assertSame('code 112-233-445 00', $nonPii['bad_snils']);
        self::assertSame('order 4242 4242 4242 4241', $nonPii['bad_card']);
        self::assertSame('7707083893', $nonPii['legal_inn10']);

        // Strict host policy via DI: redact 10-digit INN + custom medical policy detector + custom key.
        $strictHostRedactor = new OtelPiiRedactor(
            extraSensitiveKeyPatterns: ['/\Acustom_vault_pin\z/'],
            extraValueDetectors: ['oms_policy' => '/(?<![0-9A-Za-z])OMS-\d{8}(?![0-9A-Za-z])/'],
            redactTenDigitTaxId: true,
        );

        $strictResult = $strictHostRedactor->sanitizeAttributes([
            'legal_inn10' => '7707083893',
            'note' => 'Holder OMS-12345678 verified',
            'custom_vault_pin' => '9988',
        ]);

        self::assertSame('[REDACTED:inn_10]', $strictResult['legal_inn10']);
        self::assertSame('Holder [REDACTED:oms_policy] verified', $strictResult['note']);
        self::assertSame('[REDACTED:secret]', $strictResult['custom_vault_pin']);
    }

    public function testStackTraceParenthesesAndPiiUnderPreservedCorrelationKeysAreRedacted(): void
    {
        $redactor = new OtelPiiRedactor();
        $jwt = 'eyJhbGciOiJFZERTQSJ9.eyJzdWIiOiJ1MSJ9.c2lnbmF0dXJlMTIz';
        $prefixedUuid = 'deliv_0194f3a0-0001-7000-8000-000000000099';
        $traceparent = '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01';

        $trace = "#0 /app/src/Auth.php(42): AuthService->verify('+7 (999) 123-45-67', 'p@ss)word!', 'secret2')\r\n"
            ."#1 /app/src/Login.php(88): LoginController->authenticate('user@example.ru', 'foo)bar(baz)')\n"
            .'#2 {main}';

        $sanitized = $redactor->sanitizeAttributes([
            'exception.stacktrace' => $trace,
            'idempotency_key' => '112-233-445-95',
            'request_id' => '8-999-123-45-67',
            'correlation_id' => $jwt,
            'nested' => [
                'idempotency_key' => $jwt,
                'request_id' => '112-233-445-95',
                'delivery_id' => $prefixedUuid,
                'traceparent' => $traceparent,
            ],
            'free_text' => sprintf('Tracking %s for 112-233-445-95 phone 8-999-123-45-67', $prefixedUuid),
        ]);

        self::assertIsString($sanitized['exception.stacktrace']);
        self::assertStringContainsString('AuthService->verify([REDACTED:trace_args])', $sanitized['exception.stacktrace']);
        self::assertStringContainsString('LoginController->authenticate([REDACTED:trace_args])', $sanitized['exception.stacktrace']);
        self::assertStringContainsString('#2 {main}', $sanitized['exception.stacktrace']);
        self::assertStringNotContainsString('123-45-67', $sanitized['exception.stacktrace']);
        self::assertStringNotContainsString('word!', $sanitized['exception.stacktrace']);
        self::assertStringNotContainsString('secret2', $sanitized['exception.stacktrace']);
        self::assertStringNotContainsString('foo)bar', $sanitized['exception.stacktrace']);

        // Hyphenated SNILS, hyphenated phone, and JWT under preserved correlation keys must be redacted.
        self::assertSame('[REDACTED:snils]', $sanitized['idempotency_key']);
        self::assertSame('[REDACTED:phone]', $sanitized['request_id']);
        self::assertSame('[REDACTED:secret]', $sanitized['correlation_id']);
        self::assertIsArray($sanitized['nested']);
        self::assertSame('[REDACTED:secret]', $sanitized['nested']['idempotency_key']);
        self::assertSame('[REDACTED:snils]', $sanitized['nested']['request_id']);
        self::assertSame($prefixedUuid, $sanitized['nested']['delivery_id']);
        self::assertSame($traceparent, $sanitized['nested']['traceparent']);

        // Prefixed UUID remains shielded in free-text while surrounding PII is redacted.
        self::assertIsString($sanitized['free_text']);
        self::assertStringContainsString($prefixedUuid, $sanitized['free_text']);
        self::assertStringContainsString('[REDACTED:snils]', $sanitized['free_text']);
        self::assertStringContainsString('[REDACTED:phone]', $sanitized['free_text']);
    }

    public function testNeutralChassisFilesContainZeroS17ProductLiterals(): void
    {
        $forbiddenPattern = '/(?<![A-Za-z0-9_])(?:flexcrm|company_id|vaulter|comms|cns|aifina|tariffler|billium|commerz|azguard|edufy|school_id)(?![A-Za-z0-9_])|(?<![A-Za-z0-9_])(?:crm_|msg_|feed_)|FlexCrm\\\\/i';

        foreach ([
            dirname(__DIR__, 2).'/src/Fpm/FpmChildHygieneGuard.php',
            dirname(__DIR__, 2).'/src/Observability/OtelPiiRedactor.php',
        ] as $path) {
            self::assertFileExists($path);
            $source = (string) file_get_contents($path);
            self::assertSame(
                0,
                preg_match($forbiddenPattern, $source, $m),
                sprintf('S17 violation in %s: found %s', basename($path), $m[0] ?? ''),
            );
        }
    }
}
