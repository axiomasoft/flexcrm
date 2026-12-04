<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Application\Services;

use Closure;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\AgentRuntime\Domain\Contracts\PiiMasker;
use FlexCrm\Modules\AgentRuntime\Domain\PiiCategory;
use FlexCrm\Modules\AgentRuntime\Domain\TransactionBoundaryViolationException;
use JsonException;
use PDOException;
use Throwable;

/**
 * Two-pass 152-FZ Personal Data Tokenization Gateway over `acc_<hex>.ai.ai_pii_map` (`03 §4.2`, `S04`, `S11`, `S12`).
 *
 * - Pass 1 (Morphological Dictionary): inflects known `Sales` contacts and `Organization` employees
 *   across all 6 Russian grammatical cases (`nom, gen, dat, acc, ins, pre`) and initials into
 *   `[[PII:PERSON:<shortId>:<case>]]` tokens preserving grammatical agreement and subject identity.
 * - Pass 2 (FNS/SFR Checksums & Structured PII):
 *   - Corporate 10-digit INN (`ИНН-10`, weights `[2,4,10,3,5,9,4,6,8]`): **NEVER MASKED** (open legal-entity ID).
 *   - Personal 12-digit INN (`INN_FL`), 11-digit SNILS (`> 001-001-998`, mod 100/101), Passport RF (with INN-10 exclusion),
 *     E.164 Phone, Email, Luhn-validated `CARD_PAN`, and Russian residential `ADDRESS`.
 * - Cryptography: `XChaCha20-Poly1305` (`nonce 24B || ciphertext || tag 16B`, `>= 42B`) over JSON
 *   `{raw, canonical, inflections}` with `AAD = PAE([account_id, company_id, pii_category, token_short_id])`
 *   and deterministic 32-byte `hmac_blind_index` per company.
 * - S04 Transaction Boundary: detects and encrypts in memory at `Tx0`, persists to `ai.ai_pii_map`
 *   inside a short autonomous TX + `COMMIT`, and verifies return to `Tx0` before any network I/O.
 */
final readonly class PiiVaultGateway implements PiiMasker
{
    public const int DEK_BYTES = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES; // 32
    public const int NONCE_BYTES = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES; // 24
    public const int TAG_BYTES = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_ABYTES; // 16
    public const int MIN_ENCRYPTED_PAYLOAD_BYTES = 42;
    public const int BLIND_INDEX_BYTES = 32;
    public const int DEFAULT_TTL_DAYS = 90;

    private const string EXISTING_TOKEN_PATTERN = '/\[\[PII:(?:PERSON|PHONE|EMAIL|INN_FL|SNILS|PASSPORT_RF|CARD_PAN|ADDRESS):[a-z][a-z0-9_-]{1,19}(?::(?:nom|gen|dat|acc|ins|pre))?\]\]/';
    private const string EMAIL_PATTERN = "/(?<![A-Za-z0-9.!#\x24%&'*+\/=?^_`{|}~-])([A-Za-z0-9.!#\x24%&'*+\/=?^_`{|}~-]+@[A-Za-z0-9-]+(?:\.[A-Za-z0-9-]+)+)(?![A-Za-z0-9._%+-])/i";
    private const string PHONE_RU_PATTERN = '/(?<![0-9+])((?:\+7|8)[\s.-]?\(?[3489][0-9]{2}\)?[\s.-]?[0-9]{3}[\s.-]?[0-9]{2}[\s.-]?[0-9]{2})(?![0-9])/';
    private const string PHONE_INTL_PATTERN = '/(?<![0-9+])(\+[1-9][0-9]{9,14})(?![0-9])/';
    private const string SNILS_FORMATTED_PATTERN = '/(?<![0-9])([0-9]{3}[\s-][0-9]{3}[\s-][0-9]{3}[\s-][0-9]{2})(?![0-9])/';
    private const string CARD_FORMATTED_PATTERN = '/(?<![0-9])([2-6][0-9]{3}[\s-][0-9]{4}[\s-][0-9]{4}[\s-][0-9]{4,7})(?![0-9])/';
    private const string PASSPORT_CONTEXT_PATTERN = '/(?:паспорт(?:а|у|ом|е)?|пасп\.?|серия\s+и\s+номер)[\s№:#-]*([0-9]{2}[\s-]?[0-9]{2}[\s№-]*[0-9]{6})(?![0-9])/iu';
    private const string PASSPORT_FORMATTED_PATTERN = '/(?<![0-9])([0-9]{2}[\s-]?[0-9]{2}[\s№-]+[0-9]{6})(?![0-9])/u';
    private const string BARE_DIGITS_PATTERN = '/(?<![0-9])([0-9]{10,19})(?![0-9])/';
    private const string ADDRESS_PATTERN = '/((?:[0-9]{6},\s*)?(?:(?:г\.|город)\s*[А-ЯЁ][а-яё-]+,\s*)?(?:ул\.|улица|пр\.|пр-т|проспект|пер\.|переулок|б-р|бульвар|ш\.|шоссе|наб\.|набережная)\s+[А-ЯЁа-яё0-9.\s-]{2,64},\s*(?:д\.|дом)\s*[0-9]+[а-яА-Я0-9\/-]*(?:,\s*(?:корп\.|к\.|стр\.|строение)\s*[0-9]+[а-яА-Я0-9-]*)?(?:,\s*(?:кв\.|квартира|оф\.|офис)\s*[0-9]+)?)/u';

    /**
     * Fail-closed constructor requiring all persistence, key-management, TX, and subject-directory ports.
     *
     * @param Closure(Closure(): mixed): mixed $runInAutonomousTx
     *        Executes DB writes in a short autonomous tenant TX and commits immediately before returning.
     * @param Closure(array<string, mixed>): array{id: string, token_short_id: string} $upsertPiiMapping
     *        Upserts a row into `ai.ai_pii_map` and returns `{id, token_short_id}`.
     * @param Closure(string, string, string): ?array{
     *          id?: string,
     *          token_short_id: string,
     *          pii_category: string,
     *          encrypted_payload: string,
     *          dek_version: int
     *        } $findPiiMapping
     *        Loads an unexpired row from `ai.ai_pii_map` by `(companyId, piiCategory, tokenShortId)`.
     * @param Closure(string, string, int): string $dekResolver
     *        Returns raw 32-byte XChaCha20-Poly1305 DEK for `(accountId, companyId, dekVersion)`.
     * @param Closure(string, string): string $hmacKeyResolver
     *        Returns raw >= 32-byte HMAC blind-index key for `(accountId, companyId)`.
     * @param Closure(string, string): list<array{
     *          full_name: string,
     *          entity_type?: ?string,
     *          entity_id?: ?string,
     *          gender?: ?string
     *        }> $knownSubjectsProvider
     *        Loads known `Sales` contacts and `Organization` employees for `(accountId, companyId)`.
     * @param Closure(): int $transactionLevelProbe
     */
    public function __construct(
        private Closure $runInAutonomousTx,
        private Closure $upsertPiiMapping,
        private Closure $findPiiMapping,
        private Closure $dekResolver,
        private Closure $hmacKeyResolver,
        private Closure $knownSubjectsProvider,
        private Closure $transactionLevelProbe,
        private RussianNameInflector $inflector = new RussianNameInflector(),
        private int $activeDekVersion = 1,
    ) {
        if ($this->activeDekVersion < 1) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'ai.pii_invalid_dek_version',
                detail: sprintf('PiiVaultGateway activeDekVersion must be >= 1; got %d.', $this->activeDekVersion),
                httpStatusOverride: 422,
            );
        }
    }

    /**
     * Step 2 of `AgentHubMeteredModelTransport`: masks all PII recursively in `$modelRequest`
     * with `< 4 ms` budget and persists mappings in a short autonomous TX + `COMMIT` (`S04`).
     *
     * @param array<string, mixed> $modelRequest
     * @param array<string, mixed> $scopeContext
     * @return array{
     *   masked_request: array<string, mixed>,
     *   token_count: int,
     *   pii_map_id: ?string
     * }
     */
    #[\NoDiscard]
    public function maskModelRequest(
        #[\SensitiveParameter] array $modelRequest,
        array $scopeContext,
    ): array {
        // S04: Must start at Tx0 before short autonomous TX
        $this->assertTenantTx0();

        $accountId = trim((string) ($scopeContext['account_id'] ?? ''));
        $companyId = trim((string) ($scopeContext['company_id'] ?? ''));
        $actorId = trim((string) ($scopeContext['actor_id'] ?? ''));

        if ($accountId === '' || $companyId === '' || $actorId === '') {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'ai.pii_scope_invalid',
                detail: 'PiiVaultGateway requires non-empty account_id, company_id, and actor_id in scopeContext.',
                httpStatusOverride: 422,
            );
        }

        $dek = $this->resolveDekOrFail($accountId, $companyId, $this->activeDekVersion);
        $hmacKey = $this->resolveHmacKeyOrFail($accountId, $companyId);

        // Pass 1 dictionary: build 6-case morphological lookup for known company contacts & employees
        $knownSubjects = ($this->knownSubjectsProvider)($accountId, $companyId);
        $pass1Index = $this->buildPass1SubjectIndex($knownSubjects);

        /** @var array<string, array<string, mixed>> $pendingRowsByBlindHex */
        $pendingRowsByBlindHex = [];
        /** @var array<string, array{category: PiiCategory, raw: string, canonical: string, inflections: array<string, string>}> $pendingPlaintextMeta */
        $pendingPlaintextMeta = [];
        /** @var array<string, true> $usedShortIds */
        $usedShortIds = [];
        $tokenCount = 0;

        /** @var array<string, mixed> $maskedRequest */
        $maskedRequest = $this->walkAndMask(
            value: $modelRequest,
            accountId: $accountId,
            companyId: $companyId,
            actorId: $actorId,
            dek: $dek,
            hmacKey: $hmacKey,
            pass1Index: $pass1Index,
            pendingRowsByBlindHex: $pendingRowsByBlindHex,
            pendingPlaintextMeta: $pendingPlaintextMeta,
            usedShortIds: $usedShortIds,
            tokenCount: $tokenCount,
        );

        $firstPiiMapId = null;
        /** @var array<string, string> $tokenRemap */
        $tokenRemap = [];

        // Short autonomous TX + COMMIT strictly for ai.ai_pii_map persistence (`S04`)
        if ($pendingRowsByBlindHex !== []) {
            ($this->runInAutonomousTx)(function () use (
                $accountId,
                $companyId,
                $dek,
                $pendingRowsByBlindHex,
                $pendingPlaintextMeta,
                &$usedShortIds,
                &$firstPiiMapId,
                &$tokenRemap,
            ): void {
                foreach ($pendingRowsByBlindHex as $blindHex => $row) {
                    $originalTentativeShortId = (string) $row['token_short_id'];
                    $category = (string) $row['pii_category'];
                    $meta = $pendingPlaintextMeta[$blindHex];
                    $persisted = null;

                    for ($attempt = 0; $attempt < 16; ++$attempt) {
                        try {
                            $persisted = ($this->upsertPiiMapping)($row);
                            break;
                        } catch (Throwable $exception) {
                            if (! self::isTokenShortIdCollision($exception) || $attempt === 15) {
                                throw $exception;
                            }

                            $usedShortIds[$category.'|'.(string) $row['token_short_id']] = true;
                            $newShortId = $this->deriveDeterministicShortId(
                                category: $meta['category'],
                                blindIndex: (string) $row['hmac_blind_index'],
                                usedShortIds: $usedShortIds,
                            );
                            $usedShortIds[$category.'|'.$newShortId] = true;

                            $row['token_short_id'] = $newShortId;
                            $row['encrypted_payload'] = $this->encryptPayload(
                                accountId: $accountId,
                                companyId: $companyId,
                                category: $meta['category'],
                                tokenShortId: $newShortId,
                                raw: $meta['raw'],
                                canonical: $meta['canonical'],
                                inflections: $meta['inflections'],
                                dekOverride: $dek,
                                dekVersion: $this->activeDekVersion,
                            );
                        }
                    }

                    if ($persisted === null) {
                        throw new DomainProblem(
                            category: ProblemCategory::Internal,
                            errorCode: 'ai.pii_map_upsert_failed',
                            detail: 'Failed to persist 152-FZ mapping row in ai.ai_pii_map.',
                            httpStatusOverride: 500,
                        );
                    }

                    if ($firstPiiMapId === null) {
                        $firstPiiMapId = $persisted['id'];
                    }
                    $persistedShortId = $persisted['token_short_id'];
                    if ($persistedShortId !== $originalTentativeShortId) {
                        $tokenRemap[sprintf('[[PII:%s:%s]]', $category, $originalTentativeShortId)]
                            = sprintf('[[PII:%s:%s]]', $category, $persistedShortId);
                        $tokenRemap[sprintf('[[PII:%s:%s:', $category, $originalTentativeShortId)]
                            = sprintf('[[PII:%s:%s:', $category, $persistedShortId);
                    }
                }
            });
        }

        if ($tokenRemap !== []) {
            /** @var array<string, mixed> $remapped */
            $remapped = $this->remapTokensRecursive($maskedRequest, $tokenRemap);
            $maskedRequest = $remapped;
        }

        // S04: Verify autonomous TX is cleanly committed before returning control to network transport
        $this->assertTenantTx0();

        return [
            'masked_request' => $maskedRequest,
            'token_count' => $tokenCount,
            'pii_map_id' => $firstPiiMapId,
        ];
    }

    /**
     * Resolves and decrypts a single `[[PII:<CATEGORY>:<shortId>[:<case>]]]` token from `ai.ai_pii_map`
     * verifying PAE AAD (`[account_id, company_id, pii_category, token_short_id]`).
     *
     * Returns `null` (fail closed) on missing row, invalid category, or AEAD tag/AAD mismatch.
     */
    #[\NoDiscard]
    public function resolveToken(
        string $accountId,
        string $companyId,
        string $category,
        string $tokenShortId,
        ?string $grammaticalCase = null,
    ): ?string {
        $parsedCategory = PiiCategory::tryFrom($category);
        if ($parsedCategory === null) {
            return null;
        }

        $row = ($this->findPiiMapping)($companyId, $parsedCategory->value, $tokenShortId);
        if ($row === null) {
            return null;
        }

        $dekVersion = $row['dek_version'];
        $decrypted = $this->decryptPayload(
            accountId: $accountId,
            companyId: $companyId,
            category: $parsedCategory,
            tokenShortId: $tokenShortId,
            encryptedPayload: $row['encrypted_payload'],
            dekVersion: $dekVersion,
        );
        if ($decrypted === null) {
            return null;
        }

        if ($grammaticalCase !== null && $parsedCategory->supportsGrammaticalCase()) {
            $inflections = $decrypted['inflections'];
            if (isset($inflections[$grammaticalCase])) {
                return $inflections[$grammaticalCase];
            }
        }

        return $decrypted['canonical'] !== '' ? $decrypted['canonical'] : $decrypted['raw'];
    }

    /**
     * Encrypts `{raw, canonical, inflections}` with `XChaCha20-Poly1305` and PAE AAD:
     * `AAD = PAE([account_id, company_id, pii_category, token_short_id])`.
     * Output binary format: `nonce (24B) || ciphertext || tag (16B)` (`>= 42B`).
     *
     * @param array<string, string> $inflections
     */
    #[\NoDiscard]
    public function encryptPayload(
        string $accountId,
        string $companyId,
        PiiCategory $category,
        string $tokenShortId,
        #[\SensitiveParameter] string $raw,
        #[\SensitiveParameter] string $canonical,
        #[\SensitiveParameter] array $inflections = [],
        ?string $dekOverride = null,
        ?int $dekVersion = null,
    ): string {
        $version = $dekVersion ?? $this->activeDekVersion;
        $dek = $dekOverride ?? $this->resolveDekOrFail($accountId, $companyId, $version);
        if (strlen($dek) !== self::DEK_BYTES) {
            throw new DomainProblem(
                category: ProblemCategory::Unavailable,
                errorCode: 'ai.pii_dek_invalid',
                detail: sprintf('XChaCha20-Poly1305 DEK must be strictly %d bytes.', self::DEK_BYTES),
                httpStatusOverride: 503,
            );
        }

        $plaintext = json_encode(
            [
                'raw' => $raw,
                'canonical' => $canonical,
                'inflections' => $inflections,
            ],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        );

        $aad = self::buildPaeAad($accountId, $companyId, $category, $tokenShortId);
        $nonce = random_bytes(self::NONCE_BYTES);
        $ciphertextWithTag = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt(
            $plaintext,
            $aad,
            $nonce,
            $dek,
        );

        $payload = $nonce.$ciphertextWithTag;
        if (strlen($payload) < self::MIN_ENCRYPTED_PAYLOAD_BYTES) {
            throw new DomainProblem(
                category: ProblemCategory::Internal,
                errorCode: 'ai.pii_ciphertext_invalid',
                detail: 'Encrypted PII payload violated minimum 42-byte length invariant.',
                httpStatusOverride: 500,
            );
        }

        return $payload;
    }

    /**
     * Decrypts an `ai.ai_pii_map.encrypted_payload` binary blob with `XChaCha20-Poly1305` and PAE AAD.
     *
     * Fails closed (`null`) if the blob is truncated, the AAD mismatches (different `account_id`,
     * `company_id`, `pii_category`, or `token_short_id`), or the Poly1305 tag fails verification.
     *
     * @return ?array{raw: string, canonical: string, inflections: array<string, string>}
     */
    #[\NoDiscard]
    public function decryptPayload(
        string $accountId,
        string $companyId,
        PiiCategory $category,
        string $tokenShortId,
        #[\SensitiveParameter] string $encryptedPayload,
        int $dekVersion = 1,
        ?string $dekOverride = null,
    ): ?array {
        if (strlen($encryptedPayload) < self::MIN_ENCRYPTED_PAYLOAD_BYTES) {
            return null;
        }

        $dek = $dekOverride ?? $this->resolveDekOrFail($accountId, $companyId, $dekVersion);
        if (strlen($dek) !== self::DEK_BYTES) {
            return null;
        }

        $nonce = substr($encryptedPayload, 0, self::NONCE_BYTES);
        $ciphertextWithTag = substr($encryptedPayload, self::NONCE_BYTES);
        $aad = self::buildPaeAad($accountId, $companyId, $category, $tokenShortId);

        $plaintext = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(
            $ciphertextWithTag,
            $aad,
            $nonce,
            $dek,
        );

        if ($plaintext === false) {
            return null;
        }

        try {
            $decoded = json_decode($plaintext, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        if (! is_array($decoded) || ! is_string($decoded['raw'] ?? null) || ! is_string($decoded['canonical'] ?? null)) {
            return null;
        }

        /** @var array<string, string> $inflections */
        $inflections = [];
        if (is_array($decoded['inflections'] ?? null)) {
            foreach ($decoded['inflections'] as $k => $v) {
                if (is_string($k) && is_string($v)) {
                    $inflections[$k] = $v;
                }
            }
        }

        return [
            'raw' => $decoded['raw'],
            'canonical' => $decoded['canonical'],
            'inflections' => $inflections,
        ];
    }

    /**
     * Pre-Authentication Encoding (PAE) over ordered strings:
     * `LE64(count) || LE64(len(s0)) || s0 || ...`
     *
     * @param list<string> $pieces
     */
    #[\NoDiscard]
    public static function encodePae(array $pieces): string
    {
        $encoded = pack('P', count($pieces));
        foreach ($pieces as $piece) {
            $encoded .= pack('P', strlen($piece)).$piece;
        }

        return $encoded;
    }

    /**
     * Canonical AAD for `ai.ai_pii_map`: `PAE([account_id, company_id, pii_category, token_short_id])`.
     */
    #[\NoDiscard]
    public static function buildPaeAad(
        string $accountId,
        string $companyId,
        PiiCategory $category,
        string $tokenShortId,
    ): string {
        return self::encodePae([
            $accountId,
            $companyId,
            $category->value,
            $tokenShortId,
        ]);
    }

    /**
     * Computes deterministic 32-byte binary `hmac_blind_index` scoped to `(company_id, pii_category, canonical)`.
     */
    #[\NoDiscard]
    public static function computeBlindIndex(
        string $companyId,
        PiiCategory $category,
        #[\SensitiveParameter] string $canonicalNormalized,
        #[\SensitiveParameter] string $hmacKey,
    ): string {
        if (strlen($hmacKey) < self::BLIND_INDEX_BYTES) {
            throw new DomainProblem(
                category: ProblemCategory::Unavailable,
                errorCode: 'ai.pii_hmac_key_invalid',
                detail: sprintf('PiiVaultGateway HMAC blind-index key must be at least %d bytes.', self::BLIND_INDEX_BYTES),
                httpStatusOverride: 503,
            );
        }

        return hash_hmac(
            'sha256',
            self::encodePae([$companyId, $category->value, $canonicalNormalized]),
            $hmacKey,
            binary: true,
        );
    }

    /**
     * FNS 10-digit corporate INN checksum (`[2,4,10,3,5,9,4,6,8]`).
     * Valid INN-10 belongs to a legal entity and MUST NEVER be masked.
     */
    public static function isValidInn10(string $digits): bool
    {
        if (strlen($digits) !== 10 || ! ctype_digit($digits) || $digits === '0000000000') {
            return false;
        }
        if (preg_match('/\A([0-9])\1{9}\z/', $digits) === 1) {
            return false;
        }

        $weights = [2, 4, 10, 3, 5, 9, 4, 6, 8];
        $sum = 0;
        foreach ($weights as $idx => $weight) {
            $sum += ((int) $digits[$idx]) * $weight;
        }

        return (($sum % 11) % 10) === (int) $digits[9];
    }

    /**
     * FNS 12-digit personal/IP INN checksum (11th and 12th control digits).
     */
    public static function isValidInn12(string $digits): bool
    {
        if (strlen($digits) !== 12 || ! ctype_digit($digits)) {
            return false;
        }
        if (preg_match('/\A([0-9])\1{11}\z/', $digits) === 1) {
            return false;
        }

        $weights11 = [7, 2, 4, 10, 3, 5, 9, 4, 6, 8];
        $sum11 = 0;
        foreach ($weights11 as $idx => $weight) {
            $sum11 += ((int) $digits[$idx]) * $weight;
        }
        if ((($sum11 % 11) % 10) !== (int) $digits[10]) {
            return false;
        }

        $weights12 = [3, 7, 2, 4, 10, 3, 5, 9, 4, 6, 8];
        $sum12 = 0;
        foreach ($weights12 as $idx => $weight) {
            $sum12 += ((int) $digits[$idx]) * $weight;
        }

        return (($sum12 % 11) % 10) === (int) $digits[11];
    }

    /**
     * SFR 11-digit SNILS checksum (`> 001-001-998`, mod 100/101).
     */
    public static function isValidSnils(string $digits): bool
    {
        if (strlen($digits) !== 11 || ! ctype_digit($digits)) {
            return false;
        }

        $number = (int) substr($digits, 0, 9);
        if ($number <= 1_001_998) {
            return false;
        }

        $sum = 0;
        for ($i = 0; $i < 9; ++$i) {
            $sum += ((int) $digits[$i]) * (9 - $i);
        }

        if ($sum < 100) {
            $expected = $sum;
        } elseif ($sum === 100 || $sum === 101) {
            $expected = 0;
        } else {
            $remainder = $sum % 101;
            $expected = ($remainder === 100 || $remainder === 101) ? 0 : $remainder;
        }

        return $expected === (int) substr($digits, 9, 2);
    }

    /**
     * Luhn checksum for payment card PANs (16..19 digits).
     */
    public static function isValidCardPan(string $digits): bool
    {
        $len = strlen($digits);
        if ($len < 16 || $len > 19 || ! ctype_digit($digits)) {
            return false;
        }
        if (preg_match('/\A([0-9])\1+\z/', $digits) === 1) {
            return false;
        }

        $sum = 0;
        $double = false;
        for ($i = $len - 1; $i >= 0; --$i) {
            $digit = (int) $digits[$i];
            if ($double) {
                $digit *= 2;
                if ($digit > 9) {
                    $digit -= 9;
                }
            }
            $sum += $digit;
            $double = ! $double;
        }

        return ($sum % 10) === 0;
    }

    /**
     * Validates a Russian internal passport series+number (OKATO 01..99, issue year 97..99/00..30)
     * with mandatory INN-10 exclusion.
     */
    public static function isValidPassportRf(string $digits, bool $hasExplicitPassportContext = false): bool
    {
        if (strlen($digits) !== 10 || ! ctype_digit($digits)) {
            return false;
        }

        // Business invariant: legal-entity INN-10 must never be misclassified as a passport.
        if (self::isValidInn10($digits)) {
            return false;
        }

        $okato = (int) substr($digits, 0, 2);
        $year = (int) substr($digits, 2, 2);
        $serialNumber = (int) substr($digits, 4, 6);

        if ($okato < 1 || $okato > 99 || $serialNumber < 101) {
            return false;
        }

        if ($hasExplicitPassportContext) {
            return true;
        }

        return ($year >= 97 && $year <= 99) || ($year >= 0 && $year <= 30);
    }

    /**
     * Normalizes a Russian/international telephone string to canonical E.164.
     */
    #[\NoDiscard]
    public static function normalizePhoneE164(#[\SensitiveParameter] string $rawPhone): string
    {
        $digits = preg_replace('/[^0-9]/', '', $rawPhone) ?? '';
        if (strlen($digits) === 11 && $digits[0] === '8') {
            return '+7'.substr($digits, 1);
        }
        if (strlen($digits) === 11 && $digits[0] === '7') {
            return '+'.$digits;
        }

        return '+'.$digits;
    }

    /**
     * Builds a lookup index for Pass 1 from known company contacts (`Sales`) and employees (`Organization`).
     *
     * @param list<array{
     *   full_name: string,
     *   entity_type?: ?string,
     *   entity_id?: ?string,
     *   gender?: ?string
     * }> $subjects
     * @return array<string, array{
     *   canonical: string,
     *   case: string,
     *   inflections: array{nom: string, gen: string, dat: string, acc: string, ins: string, pre: string},
     *   entity_type: ?string,
     *   entity_id: ?string
     * }>
     */
    private function buildPass1SubjectIndex(array $subjects): array
    {
        /** @var array<string, array{
         *   canonical: string,
         *   case: string,
         *   inflections: array{nom: string, gen: string, dat: string, acc: string, ins: string, pre: string},
         *   entity_type: ?string,
         *   entity_id: ?string
         * }> $index
         */
        $index = [];

        foreach ($subjects as $subject) {
            $fullName = trim($subject['full_name']);
            if ($fullName === '') {
                continue;
            }
            $gender = isset($subject['gender']) && ($subject['gender'] === 'm' || $subject['gender'] === 'f')
                ? $subject['gender']
                : null;
            $inflections = $this->inflector->inflectAllCases($fullName, $gender);
            $variants = $this->inflector->buildLookupVariants($fullName, $gender);

            foreach ($variants as $surfaceLower => $case) {
                if (! isset($index[$surfaceLower])) {
                    $index[$surfaceLower] = [
                        'canonical' => $inflections['nom'],
                        'case' => $case,
                        'inflections' => $inflections,
                        'entity_type' => isset($subject['entity_type']) && $subject['entity_type'] !== ''
                            ? $subject['entity_type']
                            : null,
                        'entity_id' => isset($subject['entity_id']) && $subject['entity_id'] !== ''
                            ? $subject['entity_id']
                            : null,
                    ];
                }
            }
        }

        uksort(
            $index,
            static fn (string $a, string $b): int => strlen($b) <=> strlen($a) ?: strcmp($a, $b),
        );

        return $index;
    }

    /**
     * @param array<string, array{
     *   canonical: string,
     *   case: string,
     *   inflections: array{nom: string, gen: string, dat: string, acc: string, ins: string, pre: string},
     *   entity_type: ?string,
     *   entity_id: ?string
     * }> $pass1Index
     * @param array<string, array<string, mixed>> $pendingRowsByBlindHex
     * @param array<string, array{category: PiiCategory, raw: string, canonical: string, inflections: array<string, string>}> $pendingPlaintextMeta
     * @param array<string, true> $usedShortIds
     */
    private function walkAndMask(
        #[\SensitiveParameter] mixed $value,
        string $accountId,
        string $companyId,
        string $actorId,
        #[\SensitiveParameter] string $dek,
        #[\SensitiveParameter] string $hmacKey,
        array $pass1Index,
        array &$pendingRowsByBlindHex,
        array &$pendingPlaintextMeta,
        array &$usedShortIds,
        int &$tokenCount,
    ): mixed {
        if (is_string($value)) {
            return $this->maskText(
                text: $value,
                accountId: $accountId,
                companyId: $companyId,
                actorId: $actorId,
                dek: $dek,
                hmacKey: $hmacKey,
                pass1Index: $pass1Index,
                pendingRowsByBlindHex: $pendingRowsByBlindHex,
                pendingPlaintextMeta: $pendingPlaintextMeta,
                usedShortIds: $usedShortIds,
                tokenCount: $tokenCount,
            );
        }

        if (is_int($value)) {
            $asString = (string) $value;
            if (strlen($asString) >= 11) {
                $maskedInt = $this->maskText(
                    text: $asString,
                    accountId: $accountId,
                    companyId: $companyId,
                    actorId: $actorId,
                    dek: $dek,
                    hmacKey: $hmacKey,
                    pass1Index: $pass1Index,
                    pendingRowsByBlindHex: $pendingRowsByBlindHex,
                    pendingPlaintextMeta: $pendingPlaintextMeta,
                    usedShortIds: $usedShortIds,
                    tokenCount: $tokenCount,
                );

                return $maskedInt === $asString ? $value : $maskedInt;
            }

            return $value;
        }

        if (is_array($value)) {
            $isList = array_is_list($value);
            $result = [];
            foreach ($value as $k => $item) {
                $maskedKey = is_string($k)
                    ? $this->maskText(
                        text: $k,
                        accountId: $accountId,
                        companyId: $companyId,
                        actorId: $actorId,
                        dek: $dek,
                        hmacKey: $hmacKey,
                        pass1Index: $pass1Index,
                        pendingRowsByBlindHex: $pendingRowsByBlindHex,
                        pendingPlaintextMeta: $pendingPlaintextMeta,
                        usedShortIds: $usedShortIds,
                        tokenCount: $tokenCount,
                    )
                    : $k;
                if (! $isList && array_key_exists($maskedKey, $result)) {
                    throw new DomainProblem(
                        category: ProblemCategory::Validation,
                        errorCode: 'ai.pii_masked_key_collision',
                        detail: 'PII tokenization caused a duplicate associative key collision.',
                        httpStatusOverride: 400,
                    );
                }
                $result[$maskedKey] = $this->walkAndMask(
                    value: $item,
                    accountId: $accountId,
                    companyId: $companyId,
                    actorId: $actorId,
                    dek: $dek,
                    hmacKey: $hmacKey,
                    pass1Index: $pass1Index,
                    pendingRowsByBlindHex: $pendingRowsByBlindHex,
                    pendingPlaintextMeta: $pendingPlaintextMeta,
                    usedShortIds: $usedShortIds,
                    tokenCount: $tokenCount,
                );
            }

            return $isList ? array_values($result) : $result;
        }

        return $value;
    }

    /**
     * Executes Pass 1 (morphological names) + Pass 2 (checksum-validated identifiers) on a string.
     *
     * @param array<string, array{
     *   canonical: string,
     *   case: string,
     *   inflections: array{nom: string, gen: string, dat: string, acc: string, ins: string, pre: string},
     *   entity_type: ?string,
     *   entity_id: ?string
     * }> $pass1Index
     * @param array<string, array<string, mixed>> $pendingRowsByBlindHex
     * @param array<string, array{category: PiiCategory, raw: string, canonical: string, inflections: array<string, string>}> $pendingPlaintextMeta
     * @param array<string, true> $usedShortIds
     */
    private function maskText(
        #[\SensitiveParameter] string $text,
        string $accountId,
        string $companyId,
        string $actorId,
        #[\SensitiveParameter] string $dek,
        #[\SensitiveParameter] string $hmacKey,
        array $pass1Index,
        array &$pendingRowsByBlindHex,
        array &$pendingPlaintextMeta,
        array &$usedShortIds,
        int &$tokenCount,
    ): string {
        if ($text === '') {
            return '';
        }

        // Preserve already-tokenized [[PII:...]] spans untouched
        /** @var list<array{start: int, end: int}> $protectedSpans */
        $protectedSpans = [];
        if (str_contains($text, '[[PII:') && preg_match_all(self::EXISTING_TOKEN_PATTERN, $text, $tokMatches, PREG_OFFSET_CAPTURE) > 0) {
            foreach ($tokMatches[0] as [$matchStr, $offset]) {
                $protectedSpans[] = ['start' => $offset, 'end' => $offset + strlen($matchStr)];
            }
        }

        /** @var list<array{
         *   offset: int,
         *   length: int,
         *   priority: int,
         *   category: PiiCategory,
         *   raw: string,
         *   canonical: string,
         *   normalized: string,
         *   case: ?string,
         *   inflections: array<string, string>,
         *   entity_type: ?string,
         *   entity_id: ?string
         * }> $matches
         */
        $matches = [];

        // PASS 1: Known Sales contacts & Organization employees across 6 Russian grammatical cases
        if ($pass1Index !== []) {
            $lowerText = mb_strtolower($text, 'UTF-8');
            foreach ($pass1Index as $surfaceLower => $meta) {
                if (! str_contains($lowerText, $surfaceLower)) {
                    continue;
                }
                $pattern = '~(?<![\p{L}\p{N}])'.preg_quote($surfaceLower, '~').'(?![\p{L}\p{N}])~iu';
                if (preg_match_all($pattern, $text, $found, PREG_OFFSET_CAPTURE) > 0) {
                    foreach ($found[0] as [$rawHit, $offset]) {
                        if ($this->overlapsProtectedSpan($offset, strlen($rawHit), $protectedSpans)) {
                            continue;
                        }
                        $matches[] = [
                            'offset' => $offset,
                            'length' => strlen($rawHit),
                            'priority' => 1,
                            'category' => PiiCategory::Person,
                            'raw' => $rawHit,
                            'canonical' => $meta['canonical'],
                            'normalized' => mb_strtolower($meta['canonical'], 'UTF-8'),
                            'case' => $meta['case'],
                            'inflections' => $meta['inflections'],
                            'entity_type' => $meta['entity_type'],
                            'entity_id' => $meta['entity_id'],
                        ];
                    }
                }
            }
        }

        // PASS 2: Structured PII with FNS / SFR / Luhn / E.164 / Passport validation (INN-10 excluded!)
        $this->collectPass2Matches($text, $protectedSpans, $matches);

        if ($matches === []) {
            return $text;
        }

        // Sort deterministically: earliest offset, then longest match, then highest priority
        usort(
            $matches,
            static fn (array $a, array $b): int => $a['offset'] <=> $b['offset']
                ?: $b['length'] <=> $a['length']
                ?: $a['priority'] <=> $b['priority'],
        );

        $output = '';
        $cursor = 0;
        foreach ($matches as $hit) {
            if ($hit['offset'] < $cursor) {
                continue;
            }

            $token = $this->registerAndFormatToken(
                accountId: $accountId,
                companyId: $companyId,
                actorId: $actorId,
                dek: $dek,
                hmacKey: $hmacKey,
                category: $hit['category'],
                raw: $hit['raw'],
                canonical: $hit['canonical'],
                normalized: $hit['normalized'],
                grammaticalCase: $hit['case'],
                inflections: $hit['inflections'],
                entityType: $hit['entity_type'],
                entityId: $hit['entity_id'],
                pendingRowsByBlindHex: $pendingRowsByBlindHex,
                pendingPlaintextMeta: $pendingPlaintextMeta,
                usedShortIds: $usedShortIds,
            );

            $output .= substr($text, $cursor, $hit['offset'] - $cursor).$token;
            $cursor = $hit['offset'] + $hit['length'];
            ++$tokenCount;
        }

        return $output.substr($text, $cursor);
    }

    /**
     * @param list<array{start: int, end: int}> $protectedSpans
     * @param list<array{
     *   offset: int,
     *   length: int,
     *   priority: int,
     *   category: PiiCategory,
     *   raw: string,
     *   canonical: string,
     *   normalized: string,
     *   case: ?string,
     *   inflections: array<string, string>,
     *   entity_type: ?string,
     *   entity_id: ?string
     * }> $matches
     */
    private function collectPass2Matches(string $text, array $protectedSpans, array &$matches): void
    {
        // 1. Email
        if (str_contains($text, '@') && preg_match_all(self::EMAIL_PATTERN, $text, $found, PREG_OFFSET_CAPTURE) > 0) {
            foreach ($found[1] as [$raw, $offset]) {
                if ($this->overlapsProtectedSpan($offset, strlen($raw), $protectedSpans)) {
                    continue;
                }
                $canonical = strtolower($raw);
                $matches[] = $this->makePass2Hit($offset, strlen($raw), 2, PiiCategory::Email, $raw, $canonical, $canonical);
            }
        }

        // 2. Passport RF with explicit context (`паспорт 45 10 123456`)
        if (preg_match_all(self::PASSPORT_CONTEXT_PATTERN, $text, $found, PREG_OFFSET_CAPTURE) > 0) {
            foreach ($found[1] as [$raw, $offset]) {
                if ($this->overlapsProtectedSpan($offset, strlen($raw), $protectedSpans)) {
                    continue;
                }
                $digits = preg_replace('/[^0-9]/', '', $raw) ?? '';
                if (self::isValidPassportRf($digits, hasExplicitPassportContext: true)) {
                    $canonical = substr($digits, 0, 4).' '.substr($digits, 4, 6);
                    $matches[] = $this->makePass2Hit($offset, strlen($raw), 2, PiiCategory::PassportRf, $raw, $canonical, $digits);
                }
            }
        }

        // 3. Formatted Passport RF without explicit keyword (`45 10 123456` / `4510 654321`) — excluding INN-10 & contract labels
        if (preg_match_all(self::PASSPORT_FORMATTED_PATTERN, $text, $found, PREG_OFFSET_CAPTURE) > 0) {
            foreach ($found[1] as [$raw, $offset]) {
                if ($this->overlapsProtectedSpan($offset, strlen($raw), $protectedSpans)) {
                    continue;
                }
                $prefixWindow = mb_strtolower(substr($text, max(0, $offset - 24), min($offset, 24)), 'UTF-8');
                if (preg_match('/(?:инн|огрн|кпп|бик|договор|сч[её]т|смета|заказ|акт)\s*[№:#-]?\s*\z/u', $prefixWindow) === 1) {
                    continue;
                }
                $digits = preg_replace('/[^0-9]/', '', $raw) ?? '';
                if (self::isValidPassportRf($digits, hasExplicitPassportContext: false)) {
                    $canonical = substr($digits, 0, 4).' '.substr($digits, 4, 6);
                    $matches[] = $this->makePass2Hit($offset, strlen($raw), 4, PiiCategory::PassportRf, $raw, $canonical, $digits);
                }
            }
        }

        // 4. Formatted SNILS (`112-233-445 95`)
        if (preg_match_all(self::SNILS_FORMATTED_PATTERN, $text, $found, PREG_OFFSET_CAPTURE) > 0) {
            foreach ($found[1] as [$raw, $offset]) {
                if ($this->overlapsProtectedSpan($offset, strlen($raw), $protectedSpans)) {
                    continue;
                }
                $digits = preg_replace('/[^0-9]/', '', $raw) ?? '';
                if (self::isValidSnils($digits)) {
                    $canonical = sprintf('%s-%s-%s %s', substr($digits, 0, 3), substr($digits, 3, 3), substr($digits, 6, 3), substr($digits, 9, 2));
                    $matches[] = $this->makePass2Hit($offset, strlen($raw), 2, PiiCategory::Snils, $raw, $canonical, $digits);
                }
            }
        }

        // 5. Formatted Card PAN (`4276 3800 1234 5678`)
        if (preg_match_all(self::CARD_FORMATTED_PATTERN, $text, $found, PREG_OFFSET_CAPTURE) > 0) {
            foreach ($found[1] as [$raw, $offset]) {
                if ($this->overlapsProtectedSpan($offset, strlen($raw), $protectedSpans)) {
                    continue;
                }
                $digits = preg_replace('/[^0-9]/', '', $raw) ?? '';
                if (self::isValidCardPan($digits)) {
                    $matches[] = $this->makePass2Hit($offset, strlen($raw), 2, PiiCategory::CardPan, $raw, $digits, $digits);
                }
            }
        }

        // 6. Russian & international E.164 phones
        if (preg_match_all(self::PHONE_RU_PATTERN, $text, $found, PREG_OFFSET_CAPTURE) > 0) {
            foreach ($found[1] as [$raw, $offset]) {
                if ($this->overlapsProtectedSpan($offset, strlen($raw), $protectedSpans)) {
                    continue;
                }
                $digits = preg_replace('/[^0-9]/', '', $raw) ?? '';
                // If bare 11 digits with no separators/plus and valid SNILS, let SNILS classifier handle it.
                if ($raw === $digits && self::isValidSnils($digits)) {
                    continue;
                }
                $e164 = self::normalizePhoneE164($raw);
                $matches[] = $this->makePass2Hit($offset, strlen($raw), 3, PiiCategory::Phone, $raw, $e164, $e164);
            }
        }
        if (str_contains($text, '+') && preg_match_all(self::PHONE_INTL_PATTERN, $text, $found, PREG_OFFSET_CAPTURE) > 0) {
            foreach ($found[1] as [$raw, $offset]) {
                if ($this->overlapsProtectedSpan($offset, strlen($raw), $protectedSpans)) {
                    continue;
                }
                $e164 = self::normalizePhoneE164($raw);
                $matches[] = $this->makePass2Hit($offset, strlen($raw), 3, PiiCategory::Phone, $raw, $e164, $e164);
            }
        }

        // 7. Bare 10..19 digit numbers: INN-10 MUST stay open; INN-12, SNILS, CARD_PAN are masked
        if (preg_match_all(self::BARE_DIGITS_PATTERN, $text, $found, PREG_OFFSET_CAPTURE) > 0) {
            foreach ($found[1] as [$raw, $offset]) {
                if ($this->overlapsProtectedSpan($offset, strlen($raw), $protectedSpans)) {
                    continue;
                }
                $len = strlen($raw);
                if ($len === 10) {
                    // Explicit 152-FZ vs iFina/Sales invariant: INN-10 legal entity stays OPEN.
                    continue;
                }
                if ($len === 12 && self::isValidInn12($raw)) {
                    $matches[] = $this->makePass2Hit($offset, $len, 2, PiiCategory::InnFl, $raw, $raw, $raw);
                } elseif ($len === 11 && self::isValidSnils($raw)) {
                    $canonical = sprintf('%s-%s-%s %s', substr($raw, 0, 3), substr($raw, 3, 3), substr($raw, 6, 3), substr($raw, 9, 2));
                    $matches[] = $this->makePass2Hit($offset, $len, 3, PiiCategory::Snils, $raw, $canonical, $raw);
                } elseif ($len >= 16 && $len <= 19 && self::isValidCardPan($raw)) {
                    $matches[] = $this->makePass2Hit($offset, $len, 3, PiiCategory::CardPan, $raw, $raw, $raw);
                }
            }
        }

        // 8. Residential Russian addresses
        if (preg_match_all(self::ADDRESS_PATTERN, $text, $found, PREG_OFFSET_CAPTURE) > 0) {
            foreach ($found[1] as [$raw, $offset]) {
                if ($this->overlapsProtectedSpan($offset, strlen($raw), $protectedSpans)) {
                    continue;
                }
                $canonical = trim((string) preg_replace('/\s+/u', ' ', $raw));
                $matches[] = $this->makePass2Hit($offset, strlen($raw), 4, PiiCategory::Address, $raw, $canonical, mb_strtolower($canonical, 'UTF-8'));
            }
        }
    }

    /**
     * @return array{
     *   offset: int,
     *   length: int,
     *   priority: int,
     *   category: PiiCategory,
     *   raw: string,
     *   canonical: string,
     *   normalized: string,
     *   case: ?string,
     *   inflections: array<string, string>,
     *   entity_type: ?string,
     *   entity_id: ?string
     * }
     */
    private function makePass2Hit(
        int $offset,
        int $length,
        int $priority,
        PiiCategory $category,
        string $raw,
        string $canonical,
        string $normalized,
    ): array {
        return [
            'offset' => $offset,
            'length' => $length,
            'priority' => $priority,
            'category' => $category,
            'raw' => $raw,
            'canonical' => $canonical,
            'normalized' => $normalized,
            'case' => null,
            'inflections' => [],
            'entity_type' => null,
            'entity_id' => null,
        ];
    }

    /**
     * @param array<string, string> $inflections
     * @param array<string, array<string, mixed>> $pendingRowsByBlindHex
     * @param array<string, array{category: PiiCategory, raw: string, canonical: string, inflections: array<string, string>}> $pendingPlaintextMeta
     * @param array<string, true> $usedShortIds
     */
    private function registerAndFormatToken(
        string $accountId,
        string $companyId,
        string $actorId,
        #[\SensitiveParameter] string $dek,
        #[\SensitiveParameter] string $hmacKey,
        PiiCategory $category,
        #[\SensitiveParameter] string $raw,
        #[\SensitiveParameter] string $canonical,
        #[\SensitiveParameter] string $normalized,
        ?string $grammaticalCase,
        #[\SensitiveParameter] array $inflections,
        ?string $entityType,
        ?string $entityId,
        array &$pendingRowsByBlindHex,
        array &$pendingPlaintextMeta,
        array &$usedShortIds,
    ): string {
        $blindIndex = self::computeBlindIndex($companyId, $category, $normalized, $hmacKey);
        $blindHex = bin2hex($blindIndex);

        if (isset($pendingRowsByBlindHex[$blindHex])) {
            $tokenShortId = (string) $pendingRowsByBlindHex[$blindHex]['token_short_id'];
        } else {
            $tokenShortId = $this->deriveDeterministicShortId($category, $blindIndex, $usedShortIds);
            $usedShortIds[$category->value.'|'.$tokenShortId] = true;
            $encryptedPayload = $this->encryptPayload(
                accountId: $accountId,
                companyId: $companyId,
                category: $category,
                tokenShortId: $tokenShortId,
                raw: $raw,
                canonical: $canonical,
                inflections: $inflections,
                dekOverride: $dek,
                dekVersion: $this->activeDekVersion,
            );

            $pendingRowsByBlindHex[$blindHex] = [
                'id' => UuidV7::generate(),
                'company_id' => $companyId,
                'token_short_id' => $tokenShortId,
                'pii_category' => $category->value,
                'hmac_blind_index' => $blindIndex,
                'encrypted_payload' => $encryptedPayload,
                'dek_version' => $this->activeDekVersion,
                'subject_entity_type' => $entityType,
                'subject_entity_id' => $entityId,
                'created_by_actor_id' => $actorId,
                'ttl_days' => self::DEFAULT_TTL_DAYS,
            ];
            $pendingPlaintextMeta[$blindHex] = [
                'category' => $category,
                'raw' => $raw,
                'canonical' => $canonical,
                'inflections' => $inflections,
            ];
        }

        if ($grammaticalCase !== null && $category->supportsGrammaticalCase()) {
            return sprintf('[[PII:%s:%s:%s]]', $category->value, $tokenShortId, $grammaticalCase);
        }

        return sprintf('[[PII:%s:%s]]', $category->value, $tokenShortId);
    }

    /**
     * Derives a 12-hex-char deterministic short ID (`<= 13 chars`, within `varchar(20)` and max token `<= 48B`).
     *
     * @param array<string, true> $usedShortIds
     */
    private function deriveDeterministicShortId(PiiCategory $category, string $blindIndex, array $usedShortIds): string
    {
        $prefix = $category->shortIdPrefix();
        $primary = $prefix.substr(bin2hex($blindIndex), 0, 12);
        if (! isset($usedShortIds[$category->value.'|'.$primary])) {
            return $primary;
        }

        for ($attempt = 1; $attempt <= 64; ++$attempt) {
            $derived = hash('sha256', $blindIndex.'|attempt:'.$attempt);
            $candidate = $prefix.substr($derived, 0, 12);
            if (! isset($usedShortIds[$category->value.'|'.$candidate])) {
                return $candidate;
            }
        }

        return $prefix.bin2hex(random_bytes(6));
    }

    private static function isTokenShortIdCollision(Throwable $exception): bool
    {
        if ($exception instanceof DomainProblem && $exception->errorCode === 'ai.pii_token_collision') {
            return true;
        }

        if ($exception instanceof PDOException) {
            $sqlState = (string) $exception->getCode();
            $errorInfoState = is_array($exception->errorInfo ?? null) ? (string) ($exception->errorInfo[0] ?? '') : '';
            if (($sqlState === '23505' || $errorInfoState === '23505')
                && ! str_contains($exception->getMessage(), 'ai_pii_map_company_blind_uk')) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<array{start: int, end: int}> $protectedSpans
     */
    private function overlapsProtectedSpan(int $offset, int $length, array $protectedSpans): bool
    {
        $end = $offset + $length;
        foreach ($protectedSpans as $span) {
            if ($offset < $span['end'] && $end > $span['start']) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, string> $remap
     */
    private function remapTokensRecursive(mixed $value, array $remap): mixed
    {
        if (is_string($value)) {
            return strtr($value, $remap);
        }
        if (is_array($value)) {
            $out = [];
            foreach ($value as $k => $v) {
                $out[$k] = $this->remapTokensRecursive($v, $remap);
            }

            return array_is_list($value) ? array_values($out) : $out;
        }

        return $value;
    }

    private function resolveDekOrFail(string $accountId, string $companyId, int $dekVersion): string
    {
        $dek = ($this->dekResolver)($accountId, $companyId, $dekVersion);
        if (strlen($dek) !== self::DEK_BYTES) {
            throw new DomainProblem(
                category: ProblemCategory::Unavailable,
                errorCode: 'ai.pii_dek_invalid',
                detail: sprintf('PiiVaultGateway DEK resolver must return strictly %d bytes.', self::DEK_BYTES),
                httpStatusOverride: 503,
            );
        }

        return $dek;
    }

    private function resolveHmacKeyOrFail(string $accountId, string $companyId): string
    {
        $key = ($this->hmacKeyResolver)($accountId, $companyId);
        if (strlen($key) < self::BLIND_INDEX_BYTES) {
            throw new DomainProblem(
                category: ProblemCategory::Unavailable,
                errorCode: 'ai.pii_hmac_key_invalid',
                detail: sprintf('PiiVaultGateway HMAC key resolver must return at least %d bytes.', self::BLIND_INDEX_BYTES),
                httpStatusOverride: 503,
            );
        }

        return $key;
    }

    private function assertTenantTx0(): void
    {
        $level = ($this->transactionLevelProbe)();
        if ($level !== 0) {
            throw new TransactionBoundaryViolationException('tenant', $level);
        }
    }
}
