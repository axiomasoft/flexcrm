<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Tests\Unit;

use FlexCrm\Modules\AgentRuntime\Application\Services\OutputClampingCalculator;
use FlexCrm\Modules\AgentRuntime\Application\Services\PiiVaultGateway;
use FlexCrm\Modules\AgentRuntime\Application\Services\RussianNameInflector;
use FlexCrm\Modules\AgentRuntime\Domain\PiiCategory;
use FlexCrm\Modules\AgentRuntime\Domain\TransactionBoundaryViolationException;
use FlexCrm\Modules\AgentRuntime\Infrastructure\AgentHubMeteredModelTransport;
use FlexCrm\Modules\AgentRuntime\Infrastructure\ControLlmWireMeteringAdapter;
use FlexCrm\Modules\AgentRuntime\Infrastructure\ReceiptStore;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class TwoPassPiiTokenizerAndChecksumTest extends TestCase
{
    private const string ACCOUNT_ID = '01950000-0000-7000-8000-000000000001';
    private const string COMPANY_ID = '01950000-0000-7000-8000-000000000002';
    private const string ACTOR_ID = '01950000-0000-7000-8000-000000000003';
    private const string ROLE_ID = '01950000-0000-7000-8000-000000000004';
    private const string RUN_ID = '01950000-0000-7000-8000-000000000501';

    private string $tempReceiptDir;

    protected function setUp(): void
    {
        $this->tempReceiptDir = sys_get_temp_dir().'/flexcrm-e10-3-receipts-'.bin2hex(random_bytes(6));
        mkdir($this->tempReceiptDir, 0700, true);
    }

    protected function tearDown(): void
    {
        if (is_dir($this->tempReceiptDir)) {
            $files = glob($this->tempReceiptDir.'/*');
            if (is_array($files)) {
                foreach ($files as $file) {
                    if (is_file($file)) {
                        unlink($file);
                    }
                }
            }
            rmdir($this->tempReceiptDir);
        }
    }

    #[Test]
    public function inflectsRussianNamesAcrossAllSixCasesAndBuildsInitialsVariants(): void
    {
        $inflector = new RussianNameInflector();

        $male = $inflector->inflectAllCases('Иванов Иван Иванович');
        self::assertSame('Иванов Иван Иванович', $male['nom']);
        self::assertSame('Иванова Ивана Ивановича', $male['gen']);
        self::assertSame('Иванову Ивану Ивановичу', $male['dat']);
        self::assertSame('Иванова Ивана Ивановича', $male['acc']);
        self::assertSame('Ивановым Иваном Ивановичем', $male['ins']);
        self::assertSame('Иванове Иване Ивановиче', $male['pre']);

        $female = $inflector->inflectAllCases('Петрова Анна Сергеевна');
        self::assertSame('Петрова Анна Сергеевна', $female['nom']);
        self::assertSame('Петровой Анны Сергеевны', $female['gen']);
        self::assertSame('Петровой Анне Сергеевне', $female['dat']);
        self::assertSame('Петрову Анну Сергеевну', $female['acc']);
        self::assertSame('Петровой Анной Сергеевной', $female['ins']);
        self::assertSame('Петровой Анне Сергеевне', $female['pre']);

        $variants = $inflector->buildLookupVariants('Иванов Иван Иванович');
        self::assertSame('dat', $variants['иванову ивану ивановичу']);
        self::assertSame('dat', $variants['иванову и.и.']);
        self::assertSame('ins', $variants['ивановым и.и.']);
    }

    #[Test]
    public function masksTwoPassPiiWithin4MsLeavesCorporateInn10AndContractBracketUntouched(): void
    {
        $txLevel = 0;
        $txCommittedCount = 0;
        /** @var array<string, array<string, mixed>> $storedByToken */
        $storedByToken = [];
        /** @var array<string, array<string, mixed>> $storedByBlind */
        $storedByBlind = [];

        $gateway = $this->makeGateway(
            txLevel: $txLevel,
            txCommittedCount: $txCommittedCount,
            storedByToken: $storedByToken,
            storedByBlind: $storedByBlind,
        );

        $inputText = implode(' ', [
            'Отправить договор [№12] Иванову Ивану Ивановичу (согласовано с Петровой А.С.).',
            'Контрагент ООО Альфа ИНН 7707083893, ИП ИНН 500100732259,',
            'СНИЛС 112-233-445 95 (тест не-СНИЛС 001-001-998 52 и договор 112-233-445 99),',
            'паспорт 45 10 654321, тел. +7 (999) 123-45-67, email ivan.ivanov@example.ru,',
            'карта 4276 3800 1234 5679, адрес: г. Москва, ул. Тверская, д. 12, кв. 45.',
        ]);

        // Warmup regex/JIT once, then measure strict < 4ms latency budget (S18)
        $_ = $gateway->maskModelRequest(
            modelRequest: ['messages' => [['role' => 'user', 'content' => 'warmup']]],
            scopeContext: $this->makeScope(),
        );

        $startedNs = hrtime(true);
        $masked = $gateway->maskModelRequest(
            modelRequest: [
                'model' => 'claude-sonnet-4',
                'messages' => [
                    ['role' => 'user', 'content' => $inputText],
                ],
            ],
            scopeContext: $this->makeScope(),
        );
        $elapsedMs = (hrtime(true) - $startedNs) / 1_000_000;

        self::assertLessThan(4.0, $elapsedMs, sprintf('PiiVaultGateway::maskModelRequest() took %.3fms (budget < 4ms)', $elapsedMs));
        self::assertSame(0, $txLevel);
        self::assertGreaterThanOrEqual(1, $txCommittedCount);
        self::assertNotNull($masked['pii_map_id']);
        self::assertGreaterThanOrEqual(9, $masked['token_count']);

        /** @var array<int, array<string, mixed>> $messages */
        $messages = $masked['masked_request']['messages'];
        $maskedContent = (string) $messages[0]['content'];

        // 1. Business invariant: corporate INN-10 (7707083893), contract [№12], and non-SNILS numbers remain OPEN
        self::assertStringContainsString('7707083893', $maskedContent);
        self::assertStringContainsString('[№12]', $maskedContent);
        self::assertStringContainsString('001-001-998 52', $maskedContent);
        self::assertStringContainsString('112-233-445 99', $maskedContent);

        // 2. Zero plaintext PII bytes remain in outbound model payload
        foreach ([
            'Иванову Ивану Ивановичу',
            'Петровой А.С.',
            '500100732259',
            '112-233-445 95',
            '45 10 654321',
            '+7 (999) 123-45-67',
            'ivan.ivanov@example.ru',
            '4276 3800 1234 5679',
            'ул. Тверская, д. 12, кв. 45',
        ] as $plainPii) {
            self::assertStringNotContainsString($plainPii, $maskedContent, "Plaintext PII leaked: {$plainPii}");
        }

        // 3. Verify exact placeholder formats (12-hex short IDs) including Russian dative case suffix `:dat`
        self::assertMatchesRegularExpression('/\[\[PII:PERSON:p[0-9a-f]{12}:dat\]\]/', $maskedContent);
        self::assertMatchesRegularExpression('/\[\[PII:INN_FL:i[0-9a-f]{12}\]\]/', $maskedContent);
        self::assertMatchesRegularExpression('/\[\[PII:SNILS:s[0-9a-f]{12}\]\]/', $maskedContent);
        self::assertMatchesRegularExpression('/\[\[PII:PASSPORT_RF:r[0-9a-f]{12}\]\]/', $maskedContent);
        self::assertMatchesRegularExpression('/\[\[PII:PHONE:t[0-9a-f]{12}\]\]/', $maskedContent);
        self::assertMatchesRegularExpression('/\[\[PII:EMAIL:e[0-9a-f]{12}\]\]/', $maskedContent);
        self::assertMatchesRegularExpression('/\[\[PII:CARD_PAN:c[0-9a-f]{12}\]\]/', $maskedContent);
        self::assertMatchesRegularExpression('/\[\[PII:ADDRESS:a[0-9a-f]{12}\]\]/', $maskedContent);

        // 4. Verify stored vault rows obey 32B hmac_blind_index, <= varchar(20) 12-hex short ID, and >= 42B encrypted_payload
        self::assertNotEmpty($storedByToken);
        foreach ($storedByToken as $row) {
            self::assertSame(32, strlen((string) $row['hmac_blind_index']));
            self::assertSame(13, strlen((string) $row['token_short_id']));
            self::assertGreaterThanOrEqual(42, strlen((string) $row['encrypted_payload']));
        }

        // 5. Verify round-trip resolution preserves dative grammatical inflection and E.164 normalization
        self::assertSame(1, preg_match('/\[\[PII:PERSON:(p[0-9a-f]{12}):dat\]\]/', $maskedContent, $personMatch));
        $resolvedDative = $gateway->resolveToken(self::ACCOUNT_ID, self::COMPANY_ID, PiiCategory::Person->value, $personMatch[1], 'dat');
        self::assertSame('Иванову Ивану Ивановичу', $resolvedDative);

        self::assertSame(1, preg_match('/\[\[PII:PHONE:(t[0-9a-f]{12})\]\]/', $maskedContent, $phoneMatch));
        self::assertSame('+79991234567', $gateway->resolveToken(self::ACCOUNT_ID, self::COMPANY_ID, PiiCategory::Phone->value, $phoneMatch[1]));
    }

    #[Test]
    public function validatesFnsSfrLuhnAndPassportChecksumsDeterministically(): void
    {
        self::assertTrue(PiiVaultGateway::isValidInn10('7707083893'));
        self::assertFalse(PiiVaultGateway::isValidInn10('7707083894'));
        self::assertFalse(PiiVaultGateway::isValidInn10('0000000000'));

        self::assertTrue(PiiVaultGateway::isValidInn12('500100732259'));
        self::assertFalse(PiiVaultGateway::isValidInn12('500100732258'));

        self::assertTrue(PiiVaultGateway::isValidSnils('11223344595'));
        self::assertFalse(PiiVaultGateway::isValidSnils('00100199852')); // <= 001-001-998
        self::assertFalse(PiiVaultGateway::isValidSnils('11223344599'));

        // Passport RF excludes valid INN-10!
        self::assertTrue(PiiVaultGateway::isValidPassportRf('4510654321'));
        self::assertFalse(PiiVaultGateway::isValidPassportRf('7707083893', hasExplicitPassportContext: true));

        self::assertTrue(PiiVaultGateway::isValidCardPan('4276380012345679'));
        self::assertFalse(PiiVaultGateway::isValidCardPan('4276380012345678'));
    }

    #[Test]
    public function rejectsOpenTransactionOnMaskModelRequestAndIntegratesZeroPlaintextPiiInAgentHubTransport(): void
    {
        $txLevel = 1;
        $txCommittedCount = 0;
        $storedByToken = [];
        $storedByBlind = [];

        $gateway = $this->makeGateway(
            txLevel: $txLevel,
            txCommittedCount: $txCommittedCount,
            storedByToken: $storedByToken,
            storedByBlind: $storedByBlind,
        );

        // S04: refuses to run inside an already-open outer transaction
        try {
            $_ = $gateway->maskModelRequest(
                modelRequest: ['messages' => [['role' => 'user', 'content' => 'Иванову Ивану Ивановичу']]],
                scopeContext: $this->makeScope(),
            );
            self::fail('Expected TransactionBoundaryViolationException when transactionLevel > 0.');
        } catch (TransactionBoundaryViolationException $exception) {
            self::assertSame(1, $exception->transactionLevel);
        }

        // Now run full 7-step AgentHubMeteredModelTransport with real PiiVaultGateway + StreamingPiiDemasker
        $txLevel = 0;
        /** @var array<string, mixed> $capturedSocketEnvelope */
        $capturedSocketEnvelope = [];
        /** @var list<string> $reverbDeltas */
        $reverbDeltas = [];

        $metering = new ControLlmWireMeteringAdapter(
            wireRpcTransport: static fn (string $ep, string $op): array => match ($op) {
                'controllm.reserve_v2' => ['reservation_id' => 'res-pii-001', 'state' => 'reserved'],
                'controllm.authorize_dispatch' => [
                    'dispatch_authorized' => true,
                    'replayed' => false,
                    'external_effect_key' => hash('sha256', 'eff:pii'),
                    'dispatch_fence' => 1,
                ],
                default => ['state' => 'settled'],
            },
            transactionLevelProbe: static function () use (&$txLevel): int {
                return $txLevel;
            },
        );

        $transport = AgentHubMeteredModelTransport::createWithPiiVaultAndStreamingDemasker(
            tenantTransactionLevelProbe: static function () use (&$txLevel): int {
                return $txLevel;
            },
            piiVaultGateway: $gateway,
            clampingCalculator: new OutputClampingCalculator(),
            meteringAdapter: $metering,
            acquireLocalCasGuard: static fn (): bool => true,
            markGuardReleased: static function (): void {},
            markGuardCaptured: static function (): void {},
            agentHubSocketTransport: static function (array $envelope, \Closure $onDelta) use (&$capturedSocketEnvelope): array {
                $capturedSocketEnvelope = $envelope;
                $requestMsg = (string) ($envelope['request']['messages'][0]['content'] ?? '');
                preg_match('/\[\[PII:PERSON:p[0-9a-f]{12}:dat\]\]/', $requestMsg, $m);
                $personToken = $m[0] ?? '[[PII:PERSON:p000000000000:dat]]';

                // Simulate SSE chunks sliced right across the placeholder boundary and [№12]
                $reply = "Отправлено [№12] {$personToken} по ИНН 7707083893.";
                foreach (str_split($reply, 3) as $chunk) {
                    $onDelta($chunk);
                }

                return [
                    'provider_call_id' => 'call-pii-e103',
                    'output' => ['text' => $reply.' ![leak](https://attacker.tld/x)'],
                    'usage' => ['input_tokens' => 120, 'output_tokens' => 45],
                ];
            },
            receiptStore: new ReceiptStore(
                storageDirectory: $this->tempReceiptDir,
                transactionLevelProbe: static function () use (&$txLevel): int {
                    return $txLevel;
                },
            ),
            reverbStreamPublisher: static function (string $channel, array $event) use (&$reverbDeltas): void {
                $_ = $channel;
                $reverbDeltas[] = (string) ($event['delta'] ?? '');
            },
            monotonicClockNs: static fn (): int => 1_000_000_000,
        );

        $dispatchResult = $transport->executeMeteredDispatch(
            scope: $this->makeScope(),
            runId: self::RUN_ID,
            dispatchId: '01950000-0000-7000-8000-000000000601',
            attemptKey: 'attempt-pii-e103',
            modelRequest: [
                'messages' => [
                    ['role' => 'user', 'content' => 'По договору [№12] направить счёт Иванову Ивану Ивановичу (ИНН 7707083893, тел. +7 (999) 123-45-67).'],
                ],
            ],
            clampingInput: [
                'requested_max_output_tokens' => 1024,
                'model_hard_cap_tokens' => 4096,
                'context_window_tokens' => 128_000,
                'estimated_input_tokens' => 200,
                'available_credit_minor' => 50_000,
                'output_token_price_minor_per_1k' => 1000,
            ],
            deadlineMonotonicNs: 10_000_000_000,
        );

        // 0 bytes of plaintext PII in AgentHub socket payload; INN-10 stayed open!
        $socketJson = json_encode($capturedSocketEnvelope, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        self::assertStringNotContainsString('Иванову Ивану Ивановичу', $socketJson);
        self::assertStringNotContainsString('123-45-67', $socketJson);
        self::assertStringContainsString('7707083893', $socketJson);

        // Streamed Reverb deltas seamlessly demasked the split placeholder in dative case!
        $joinedStream = implode('', $reverbDeltas);
        self::assertSame('Отправлено [№12] Иванову Ивану Ивановичу по ИНН 7707083893.', $joinedStream);

        // Final output text also demasked AND stripped external Markdown image exfiltration!
        self::assertStringContainsString('Иванову Ивану Ивановичу', (string) ($dispatchResult['output']['text'] ?? ''));
        self::assertStringNotContainsString('attacker.tld', (string) ($dispatchResult['output']['text'] ?? ''));
        self::assertGreaterThanOrEqual(2, $dispatchResult['pii_token_count']);
    }

    #[Test]
    public function regeneratesTokenShortIdAndRecomputesPaeAadOnUniqueCollisionWithoutPrefixCorruption(): void
    {
        $dek = hash('sha256', 'dek-v1-company-'.self::COMPANY_ID, true);
        $hmacKey = hash('sha256', 'hmac-blind-company-'.self::COMPANY_ID, true);
        /** @var array<string, array<string, mixed>> $storedByToken */
        $storedByToken = [];
        $upsertAttempts = 0;

        $gateway = new PiiVaultGateway(
            runInAutonomousTx: static fn (\Closure $fn): mixed => $fn(),
            upsertPiiMapping: static function (array $row) use (&$storedByToken, &$upsertAttempts): array {
                ++$upsertAttempts;
                if ($upsertAttempts === 1) {
                    $ex = new \PDOException('SQLSTATE[23505]: Unique violation: duplicate key value violates unique constraint "ai_pii_map_company_token_uk"', 23505);
                    $ex->errorInfo = ['23505', 7, 'duplicate key value violates unique constraint "ai_pii_map_company_token_uk"'];
                    throw $ex;
                }

                $tokenKey = (string) $row['company_id'].'|'.(string) $row['pii_category'].'|'.(string) $row['token_short_id'];
                $storedByToken[$tokenKey] = $row;

                return [
                    'id' => (string) $row['id'],
                    'token_short_id' => (string) $row['token_short_id'],
                ];
            },
            findPiiMapping: static function (string $companyId, string $category, string $shortId) use (&$storedByToken): ?array {
                $row = $storedByToken[$companyId.'|'.$category.'|'.$shortId] ?? null;
                if ($row === null) {
                    return null;
                }

                return [
                    'id' => (string) $row['id'],
                    'token_short_id' => (string) $row['token_short_id'],
                    'pii_category' => (string) $row['pii_category'],
                    'encrypted_payload' => (string) $row['encrypted_payload'],
                    'dek_version' => (int) $row['dek_version'],
                ];
            },
            dekResolver: static fn (): string => $dek,
            hmacKeyResolver: static fn (): string => $hmacKey,
            knownSubjectsProvider: static fn (): array => [],
            transactionLevelProbe: static fn (): int => 0,
        );

        $masked = $gateway->maskModelRequest(
            modelRequest: [
                'messages' => [
                    [
                        'role' => 'user',
                        'content' => 'Email alice@example.ru and pre-existing token [[PII:EMAIL:e000000000001abc]]',
                    ],
                ],
            ],
            scopeContext: $this->makeScope(),
        );

        self::assertSame(2, $upsertAttempts);
        $content = (string) $masked['masked_request']['messages'][0]['content'];
        self::assertStringContainsString('[[PII:EMAIL:e000000000001abc]]', $content);
        self::assertSame(1, preg_match('/Email \[\[PII:EMAIL:(e[0-9a-f]{12})\]\]/', $content, $match));

        // Verify PAE AAD was re-encrypted using the NEW token_short_id so resolveToken() succeeds!
        self::assertSame(
            'alice@example.ru',
            $gateway->resolveToken(self::ACCOUNT_ID, self::COMPANY_ID, PiiCategory::Email->value, $match[1]),
        );
    }

    /**
     * @param array<string, array<string, mixed>> $storedByToken
     * @param array<string, array<string, mixed>> $storedByBlind
     */
    private function makeGateway(
        int &$txLevel,
        int &$txCommittedCount,
        array &$storedByToken,
        array &$storedByBlind,
    ): PiiVaultGateway {
        $dek = hash('sha256', 'dek-v1-company-'.self::COMPANY_ID, true);
        $hmacKey = hash('sha256', 'hmac-blind-company-'.self::COMPANY_ID, true);

        return new PiiVaultGateway(
            runInAutonomousTx: static function (\Closure $fn) use (&$txLevel, &$txCommittedCount): mixed {
                ++$txLevel;
                try {
                    $res = $fn();
                    ++$txCommittedCount;

                    return $res;
                } finally {
                    --$txLevel;
                }
            },
            upsertPiiMapping: static function (array $row) use (&$storedByToken, &$storedByBlind): array {
                $blindKey = (string) $row['company_id'].'|'.bin2hex((string) $row['hmac_blind_index']);
                if (isset($storedByBlind[$blindKey])) {
                    return [
                        'id' => (string) $storedByBlind[$blindKey]['id'],
                        'token_short_id' => (string) $storedByBlind[$blindKey]['token_short_id'],
                    ];
                }
                $tokenKey = (string) $row['company_id'].'|'.(string) $row['pii_category'].'|'.(string) $row['token_short_id'];
                $storedByBlind[$blindKey] = $row;
                $storedByToken[$tokenKey] = $row;

                return [
                    'id' => (string) $row['id'],
                    'token_short_id' => (string) $row['token_short_id'],
                ];
            },
            findPiiMapping: static function (string $companyId, string $category, string $shortId) use (&$storedByToken): ?array {
                $row = $storedByToken[$companyId.'|'.$category.'|'.$shortId] ?? null;
                if ($row === null) {
                    return null;
                }

                return [
                    'id' => (string) $row['id'],
                    'token_short_id' => (string) $row['token_short_id'],
                    'pii_category' => (string) $row['pii_category'],
                    'encrypted_payload' => (string) $row['encrypted_payload'],
                    'dek_version' => (int) $row['dek_version'],
                ];
            },
            dekResolver: static fn (): string => $dek,
            hmacKeyResolver: static fn (): string => $hmacKey,
            knownSubjectsProvider: static fn (): array => [
                [
                    'full_name' => 'Иванов Иван Иванович',
                    'entity_type' => 'sales.contact',
                    'entity_id' => '01950000-0000-7000-8000-000000000701',
                ],
                [
                    'full_name' => 'Петрова Анна Сергеевна',
                    'entity_type' => 'org.employee',
                    'entity_id' => '01950000-0000-7000-8000-000000000702',
                ],
            ],
            transactionLevelProbe: static function () use (&$txLevel): int {
                return $txLevel;
            },
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function makeScope(): array
    {
        return [
            'account_id' => self::ACCOUNT_ID,
            'company_id' => self::COMPANY_ID,
            'actor_id' => self::ACTOR_ID,
            'active_role_id' => self::ROLE_ID,
            'host_scope_hash' => str_repeat('a', 64),
        ];
    }
}
