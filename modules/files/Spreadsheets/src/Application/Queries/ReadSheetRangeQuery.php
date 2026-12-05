<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Spreadsheets\Application\Queries;

use Closure;
use FlexCrm\Modules\Spreadsheets\Domain\Problems\SpreadsheetsProblems;
use FlexCrm\Modules\Spreadsheets\Domain\Shared\IdleTransaction;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\ExposeWire;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

/**
 * MCP `sheets_read_sheet_range` — reads up to 500 cells with `workbook_rev` and a 900s AEAD `read_token`.
 */
#[Operation(
    id: 'sheets.ranges.read',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    summary: 'Read up to 500 cells from a spreadsheet range with workbook_rev and 900s AEAD read_token.',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/sheets/workbooks/{nodeId}/range')]
#[ExposeWire(
    path: '/internal/v1/sheets/ranges/read',
    allowedCallers: ['files', 'ai'],
    mutation: false,
)]
#[ExposeMcp(
    name: 'sheets_read_sheet_range',
    description: 'Read up to 500 cells from an authorized spreadsheet range with workbook_rev and a 900s AEAD read_token.',
    readOnlyHint: true,
)]
#[RequiresPermission('sheets.workbook.view')]
#[RequiresEntitlement(featureKey: 'sheets.core.enabled', appSlot: 'addon:sheets')]
final readonly class ReadSheetRangeQuery
{
    public const int MAX_CELLS = 500;
    public const int MAX_READ_TOKEN_TTL_SECONDS = 900;
    private const string UUID_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i';

    /**
     * @param Closure(string, string, string, string, string, OperationContext): ?array<string, mixed> $rangeReader
     * @param ?Closure(): int $clockSeconds
     */
    public function __construct(
        private Closure $rangeReader,
        private IdleTransaction $idle,
        private string $aeadKey = '',
        private ?Closure $clockSeconds = null,
    ) {}

    #[\NoDiscard]
    public function execute(ReadSheetRangeInput $input, OperationContext $ctx): ReadSheetRangeOutput
    {
        $this->idle->assertIdle();

        if (preg_match(self::UUID_PATTERN, $input->nodeId) !== 1
            || trim($input->sheetId) === ''
            || trim($input->range) === '' || mb_strlen($input->range) > 63) {
            throw SpreadsheetsProblems::fromCode('validation_failed', 422, detail: 'Valid nodeId, sheetId, and range (1..63 chars) are required.');
        }

        $companyId = $ctx->activeCompanyId?->value ?? throw SpreadsheetsProblems::fromCode('scope_required', 403);
        $data = ($this->rangeReader)(
            $ctx->accountId->value,
            $companyId,
            strtolower($input->nodeId),
            $input->sheetId,
            $input->range,
            $ctx,
        );

        if ($data === null) {
            throw SpreadsheetsProblems::fromCode('workbook_not_found', 404, detail: 'Spreadsheet range not found.');
        }

        /** @var list<array<string, mixed>> $rawCells */
        $rawCells = array_values((array) ($data['cells'] ?? []));
        if (count($rawCells) > self::MAX_CELLS) {
            throw SpreadsheetsProblems::fromCode(
                'range_limit_exceeded',
                422,
                detail: sprintf('Spreadsheet read range exceeds max %d cells.', self::MAX_CELLS),
            );
        }

        $workbookRev = self::requireWorkbookRevision($data['workbook_rev'] ?? null);
        $ttl = min(self::MAX_READ_TOKEN_TTL_SECONDS, max(1, (int) ($data['ttl_seconds'] ?? self::MAX_READ_TOKEN_TTL_SECONDS)));
        $now = $this->clockSeconds !== null ? ($this->clockSeconds)() : time();

        $token = self::sealReadToken(
            key: $this->aeadKey,
            accountId: $ctx->accountId->value,
            companyId: $companyId,
            actorUserId: $ctx->actorUserId->value,
            nodeId: strtolower($input->nodeId),
            sheetId: $input->sheetId,
            workbookRev: $workbookRev,
            issuedAt: $now,
            ttlSeconds: $ttl,
        );

        return new ReadSheetRangeOutput(
            nodeId: strtolower($input->nodeId),
            sheetId: $input->sheetId,
            range: $input->range,
            workbookRev: $workbookRev,
            cells: $rawCells,
            readToken: $token,
            expiresAt: gmdate('Y-m-d\TH:i:s\Z', $now + $ttl),
        );
    }

    public static function sealReadToken(
        string $key,
        string $accountId,
        string $companyId,
        string $actorUserId,
        string $nodeId,
        string $sheetId,
        int $workbookRev,
        int $issuedAt,
        int $ttlSeconds = self::MAX_READ_TOKEN_TTL_SECONDS,
    ): string {
        if ($ttlSeconds < 1 || $ttlSeconds > self::MAX_READ_TOKEN_TTL_SECONDS) {
            throw SpreadsheetsProblems::fromCode('invalid_read_token_ttl', 422, detail: 'AEAD read_token TTL must be <= 900s.');
        }

        $claims = json_encode([
            'v' => 1,
            'acc' => strtolower($accountId),
            'cmp' => strtolower($companyId),
            'act' => strtolower($actorUserId),
            'nod' => strtolower($nodeId),
            'sht' => $sheetId,
            'rev' => $workbookRev,
            'iat' => $issuedAt,
            'exp' => $issuedAt + $ttlSeconds,
        ], JSON_THROW_ON_ERROR);

        $nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
        $aad = strtolower($accountId).'|'.strtolower($companyId).'|'.strtolower($nodeId);
        $cipher = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($claims, $aad, $nonce, self::resolveKey($key));

        return rtrim(strtr(base64_encode($nonce.$cipher), '+/', '-_'), '=');
    }

    /**
     * @return array{acc: string, cmp: string, act: string, nod: string, sht: string, rev: int, iat: int, exp: int}
     */
    #[\NoDiscard]
    public static function verifyReadToken(
        string $token,
        string $key,
        OperationContext $ctx,
        string $nodeId,
        int $now,
    ): array {
        $resolvedKey = self::resolveKey($key);
        $companyId = $ctx->activeCompanyId?->value ?? throw SpreadsheetsProblems::fromCode('scope_required', 403);
        $raw = base64_decode(strtr($token, '-_', '+/'), true);
        $nonceLen = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;
        if ($raw === false || strlen($raw) <= $nonceLen) {
            throw SpreadsheetsProblems::fromCode('invalid_read_token', 401, detail: 'Malformed AEAD read_token.');
        }

        $nonce = substr($raw, 0, $nonceLen);
        $cipher = substr($raw, $nonceLen);
        $aad = strtolower($ctx->accountId->value).'|'.strtolower($companyId).'|'.strtolower($nodeId);
        $plain = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt($cipher, $aad, $nonce, $resolvedKey);
        if ($plain === false) {
            throw SpreadsheetsProblems::fromCode('invalid_read_token', 401, detail: 'AEAD read_token decryption failed.');
        }

        try {
            $claims = json_decode($plain, true, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw SpreadsheetsProblems::fromCode('invalid_read_token', 401, detail: 'Malformed AEAD read_token JSON.');
        }

        if (! is_array($claims)
            || ($claims['acc'] ?? null) !== strtolower($ctx->accountId->value)
            || ($claims['cmp'] ?? null) !== strtolower($companyId)
            || ($claims['act'] ?? null) !== strtolower($ctx->actorUserId->value)
            || ($claims['nod'] ?? null) !== strtolower($nodeId)
            || ! is_int($claims['rev'] ?? null)
            || $claims['rev'] < 1
            || $claims['rev'] > 9_007_199_254_740_991
            || ! is_int($claims['iat'] ?? null)
            || ! is_int($claims['exp'] ?? null)) {
            throw SpreadsheetsProblems::fromCode('forbidden', 403, detail: 'AEAD read_token binding mismatch.');
        }

        if (($claims['exp'] - $claims['iat']) > self::MAX_READ_TOKEN_TTL_SECONDS || $claims['exp'] <= $now) {
            throw SpreadsheetsProblems::fromCode('read_token_expired', 401, detail: 'AEAD read_token expired (> 900s).');
        }

        return $claims;
    }

    /** Stored workbook revision. Missing and non-positive values are not a proof. */
    public static function requireWorkbookRevision(mixed $revision): int
    {
        if (! is_int($revision) || $revision < 1 || $revision > 9_007_199_254_740_991) {
            throw SpreadsheetsProblems::fromCode(
                'workbook_proof_required',
                409,
                detail: 'A positive workbook revision proof is required.',
            );
        }

        return $revision;
    }

    private static function resolveKey(string $key): string
    {
        if (trim($key) === '') {
            throw SpreadsheetsProblems::fromCode('aead_key_missing', 503, detail: 'AEAD read_token encryption key is not configured.');
        }

        if (strlen($key) === SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES) {
            return $key;
        }

        return hash('sha256', $key, true);
    }
}

final readonly class ReadSheetRangeInput
{
    public function __construct(
        public string $nodeId,
        public string $sheetId,
        public string $range,
    ) {}
}

final readonly class ReadSheetRangeOutput
{
    /**
     * @param list<array<string, mixed>> $cells
     */
    public function __construct(
        public string $nodeId,
        public string $sheetId,
        public string $range,
        public int $workbookRev,
        public array $cells,
        public string $readToken,
        public string $expiresAt,
    ) {}
}
