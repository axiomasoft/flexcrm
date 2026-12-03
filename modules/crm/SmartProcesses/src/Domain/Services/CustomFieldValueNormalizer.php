<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SmartProcesses\Domain\Services;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\SmartProcesses\Domain\Entities\CustomFieldDefinition;
use FlexCrm\Sdk\ValueObjects\DateRangeValue;
use FlexCrm\Sdk\Entity\EntityTypeKey;
use InvalidArgumentException;
use Normalizer;

/**
 * Pure domain normalizer for all 17 canonical ConstructorSDK custom field types.
 *
 * Guarantees:
 * - Zero IEEE-754 `float` anywhere (strictly rejects float inputs; money uses bigint minor units + ISO-4217 char(3)).
 * - Exact scale normalization (0..6) for `decimal_scaled`.
 * - Multi-value projection (`enum_multi` with `array_ord = 0, 1, ...`).
 * - `vaulter_file` strictly references a node UUID / `urn:flex:file:<uuid>` (zero inline blob/base64 payloads).
 * - Deterministic SHA-256 `norm_hash` (64-char hex / 32-byte binary) for `smart_process.custom_field_unique_values`.
 */
final readonly class CustomFieldValueNormalizer
{
    private const string UUID_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i';

    private const string VAULTER_URN_PATTERN = '/\Aurn:flex:file:([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})\z/i';

    private const string CURRENCY_PATTERN = '/\A[A-Z]{3}\z/';

    private const string DECIMAL_PATTERN = '/\A(-?)(0|[1-9][0-9]{0,17})(?:\.([0-9]{1,6}))?\z/';

    private const string DATE_ONLY_PATTERN = '/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/';

    private const string ATOM_PATTERN = '/\A[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}(?:\.[0-9]{1,6})?(?:Z|[+-](?:[01][0-9]|2[0-3]):[0-5][0-9])\z/';

    /**
     * Normalizes a custom field value and produces its canonical JSON value, sidecar leakproof index rows,
     * optional SHA-256 unique hash (hex), and optional reverse entity references.
     *
     * @return array{
     *     canonical_value: mixed,
     *     index_entries: list<array{
     *         field_uid: string,
     *         array_ord: int,
     *         val_text: ?string,
     *         val_num: ?int,
     *         val_decimal: ?string,
     *         currency_code: ?string,
     *         val_ts: ?string,
     *         val_range: ?string,
     *         val_uuid: ?string,
     *         val_bool: ?bool
     *     }>,
     *     unique_hash_hex: ?string,
     *     entity_refs: list<array{
     *         field_uid: string,
     *         target_entity_type: string,
     *         target_entity_id: string
     *     }>
     * }
     */
    #[\NoDiscard]
    public function normalize(CustomFieldDefinition $definition, mixed $rawValue): array
    {
        if ($rawValue === null) {
            if ($definition->isRequired) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'smart_process.required_field_missing',
                    detail: sprintf('Required custom field "%s" (%s) cannot be null.', $definition->fieldSlug, $definition->fieldUid),
                );
            }

            return [
                'canonical_value' => null,
                'index_entries' => [],
                'unique_hash_hex' => null,
                'entity_refs' => [],
            ];
        }

        if (is_float($rawValue)) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'smart_process.float_forbidden',
                detail: sprintf('Floating-point values are forbidden for custom field "%s".', $definition->fieldUid),
            );
        }

        return match ($definition->fieldType) {
            'text' => $this->normalizeText($definition, $rawValue, allowIndex: true),
            'long_text' => $this->normalizeText($definition, $rawValue, allowIndex: false),
            'integer' => $this->normalizeInteger($definition, $rawValue),
            'decimal_scaled' => $this->normalizeDecimalScaled($definition, $rawValue),
            'money' => $this->normalizeMoney($definition, $rawValue),
            'boolean' => $this->normalizeBoolean($definition, $rawValue),
            'date' => $this->normalizeDate($definition, $rawValue),
            'datetime' => $this->normalizeDateTime($definition, $rawValue),
            'date_range' => $this->normalizeDateRange($definition, $rawValue),
            'enum_single' => $this->normalizeEnumSingle($definition, $rawValue),
            'enum_multi' => $this->normalizeEnumMulti($definition, $rawValue),
            'dictionary_ref', 'user_ref', 'department_ref' => $this->normalizeUuidRef($definition, $rawValue),
            'entity_ref' => $this->normalizeEntityRef($definition, $rawValue),
            'vaulter_file' => $this->normalizeVaulterFile($definition, $rawValue),
            'formula' => [
                'canonical_value' => is_scalar($rawValue) ? $rawValue : null,
                'index_entries' => [],
                'unique_hash_hex' => null,
                'entity_refs' => [],
            ],
            default => throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'smart_process.unsupported_field_type',
                detail: sprintf('Unsupported field type "%s".', $definition->fieldType),
            ),
        };
    }

    /**
     * Normalizes a single filter value for leakproof sidecar SQL queries.
     *
     * @return array{column: string, value: string|int|bool|null, currency_code: ?string}
     */
    #[\NoDiscard]
    public function normalizeFilterValue(CustomFieldDefinition $definition, mixed $rawValue): array
    {
        $column = CustomFieldDefinition::indexColumnForType($definition->fieldType);
        if ($column === null || ! $definition->isIndexed) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'smart_process.field_not_indexed',
                detail: sprintf('Custom field "%s" is not indexed for leakproof search.', $definition->fieldUid),
            );
        }

        if ($rawValue === null) {
            return ['column' => $column, 'value' => null, 'currency_code' => null];
        }

        $normalized = $this->normalize($definition, $rawValue);
        $entry = $normalized['index_entries'][0] ?? null;
        if ($entry === null) {
            return ['column' => $column, 'value' => null, 'currency_code' => null];
        }

        /** @var string|int|bool|null $typedVal */
        $typedVal = $entry[$column] ?? null;

        return [
            'column' => $column,
            'value' => $typedVal,
            'currency_code' => $entry['currency_code'],
        ];
    }

    /**
     * Canonical NFKC + trimmed + lowercase text normalization for deterministic indexing & SHA-256 hashing.
     */
    #[\NoDiscard]
    public static function canonicalizeText(string $value): string
    {
        $trimmed = trim($value);
        if (class_exists(Normalizer::class)) {
            $nfkc = Normalizer::normalize($trimmed, Normalizer::FORM_KC);
            if (is_string($nfkc)) {
                $trimmed = $nfkc;
            }
        }

        return mb_strtolower($trimmed, 'UTF-8');
    }

    #[\NoDiscard]
    public static function hashNormalizedString(string $normalizedPayload): string
    {
        return hash('sha256', $normalizedPayload);
    }

    /**
     * @return array{canonical_value: string, index_entries: list<array<string, mixed>>, unique_hash_hex: ?string, entity_refs: list<array{field_uid: string, target_entity_type: string, target_entity_id: string}>}
     */
    private function normalizeText(CustomFieldDefinition $definition, mixed $rawValue, bool $allowIndex): array
    {
        if (! is_string($rawValue)) {
            throw $this->invalidType($definition, 'string');
        }
        if (str_contains($rawValue, "\0")) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'smart_process.invalid_field_value',
                detail: sprintf('Field "%s" must not contain NUL bytes.', $definition->fieldUid),
            );
        }

        $trimmed = trim($rawValue);
        if ($definition->isRequired && $trimmed === '') {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'smart_process.required_field_missing',
                detail: sprintf('Required field "%s" cannot be empty.', $definition->fieldUid),
            );
        }

        $canonicalText = self::canonicalizeText($trimmed);
        $entries = [];
        if ($allowIndex && $definition->isIndexed && $canonicalText !== '') {
            $row = $this->emptyIndexRow($definition->fieldUid, 0);
            $row['val_text'] = $canonicalText;
            $entries[] = $row;
        }

        return [
            'canonical_value' => $trimmed,
            'index_entries' => $entries,
            'unique_hash_hex' => ($allowIndex && $definition->isUnique && $canonicalText !== '')
                ? self::hashNormalizedString('text:'.$canonicalText)
                : null,
            'entity_refs' => [],
        ];
    }

    /**
     * @return array{canonical_value: int, index_entries: list<array<string, mixed>>, unique_hash_hex: ?string, entity_refs: list<array{field_uid: string, target_entity_type: string, target_entity_id: string}>}
     */
    private function normalizeInteger(CustomFieldDefinition $definition, mixed $rawValue): array
    {
        if (! is_int($rawValue)) {
            throw $this->invalidType($definition, 'integer');
        }

        $entries = [];
        if ($definition->isIndexed) {
            $row = $this->emptyIndexRow($definition->fieldUid, 0);
            $row['val_num'] = $rawValue;
            $entries[] = $row;
        }

        return [
            'canonical_value' => $rawValue,
            'index_entries' => $entries,
            'unique_hash_hex' => $definition->isUnique
                ? self::hashNormalizedString('integer:'.$rawValue)
                : null,
            'entity_refs' => [],
        ];
    }

    /**
     * @return array{canonical_value: string, index_entries: list<array<string, mixed>>, unique_hash_hex: ?string, entity_refs: list<array{field_uid: string, target_entity_type: string, target_entity_id: string}>}
     */
    private function normalizeDecimalScaled(CustomFieldDefinition $definition, mixed $rawValue): array
    {
        if (is_int($rawValue)) {
            $rawStr = (string) $rawValue;
        } elseif (is_string($rawValue)) {
            $rawStr = trim($rawValue);
        } else {
            throw $this->invalidType($definition, 'exact decimal string');
        }

        if (preg_match(self::DECIMAL_PATTERN, $rawStr, $m) !== 1) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'smart_process.invalid_decimal_value',
                detail: sprintf('Field "%s" requires an exact decimal string without float exponent.', $definition->fieldUid),
            );
        }

        $scale = $definition->decimalScale ?? 0;
        $sign = $m[1];
        $intPart = $m[2];
        $fracPart = $m[3] ?? '';

        if (strlen($fracPart) > $scale) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'smart_process.decimal_scale_exceeded',
                detail: sprintf('Field "%s" allows at most %d fractional digits.', $definition->fieldUid, $scale),
            );
        }

        $paddedFrac = $scale > 0 ? str_pad($fracPart, $scale, '0', STR_PAD_RIGHT) : '';
        $isZero = $intPart === '0' && ($paddedFrac === '' || trim($paddedFrac, '0') === '');
        $normalized = ($isZero ? '' : $sign).$intPart.($scale > 0 ? '.'.$paddedFrac : '');

        $entries = [];
        if ($definition->isIndexed) {
            $row = $this->emptyIndexRow($definition->fieldUid, 0);
            $row['val_decimal'] = $normalized;
            $entries[] = $row;
        }

        return [
            'canonical_value' => $normalized,
            'index_entries' => $entries,
            'unique_hash_hex' => $definition->isUnique
                ? self::hashNormalizedString('decimal:'.$scale.':'.$normalized)
                : null,
            'entity_refs' => [],
        ];
    }

    /**
     * Money is strictly stored as minor units (`int` bigint) + ISO-4217 3-letter uppercase currency. Zero floats.
     *
     * @return array{canonical_value: array{amount_minor: int, currency: string}, index_entries: list<array<string, mixed>>, unique_hash_hex: ?string, entity_refs: list<array{field_uid: string, target_entity_type: string, target_entity_id: string}>}
     */
    private function normalizeMoney(CustomFieldDefinition $definition, mixed $rawValue): array
    {
        if (! is_array($rawValue)) {
            throw $this->invalidType($definition, 'money object {amount_minor: int, currency: string}');
        }

        $amountMinor = $rawValue['amount_minor'] ?? null;
        $currency = $rawValue['currency'] ?? null;

        if (is_float($amountMinor) || ! is_int($amountMinor)) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'smart_process.money_requires_minor_int',
                detail: sprintf('Money field "%s" requires integer amount_minor (floats are forbidden).', $definition->fieldUid),
            );
        }

        if (! is_string($currency)) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'smart_process.invalid_currency_code',
                detail: sprintf('Money field "%s" requires a 3-letter ISO-4217 currency code.', $definition->fieldUid),
            );
        }

        $currency = strtoupper(trim($currency));
        if (preg_match(self::CURRENCY_PATTERN, $currency) !== 1) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'smart_process.invalid_currency_code',
                detail: sprintf('Money field "%s" currency "%s" must match ^[A-Z]{3}$.', $definition->fieldUid, $currency),
            );
        }

        $entries = [];
        if ($definition->isIndexed) {
            $row = $this->emptyIndexRow($definition->fieldUid, 0);
            $row['val_num'] = $amountMinor;
            $row['currency_code'] = $currency;
            $entries[] = $row;
        }

        return [
            'canonical_value' => [
                'amount_minor' => $amountMinor,
                'currency' => $currency,
            ],
            'index_entries' => $entries,
            'unique_hash_hex' => $definition->isUnique
                ? self::hashNormalizedString(sprintf('money:%d:%s', $amountMinor, $currency))
                : null,
            'entity_refs' => [],
        ];
    }

    /**
     * @return array{canonical_value: bool, index_entries: list<array<string, mixed>>, unique_hash_hex: null, entity_refs: list<array{field_uid: string, target_entity_type: string, target_entity_id: string}>}
     */
    private function normalizeBoolean(CustomFieldDefinition $definition, mixed $rawValue): array
    {
        if (! is_bool($rawValue)) {
            throw $this->invalidType($definition, 'boolean');
        }

        $entries = [];
        if ($definition->isIndexed) {
            $row = $this->emptyIndexRow($definition->fieldUid, 0);
            $row['val_bool'] = $rawValue;
            $entries[] = $row;
        }

        return [
            'canonical_value' => $rawValue,
            'index_entries' => $entries,
            'unique_hash_hex' => null,
            'entity_refs' => [],
        ];
    }

    /**
     * @return array{canonical_value: string, index_entries: list<array<string, mixed>>, unique_hash_hex: ?string, entity_refs: list<array{field_uid: string, target_entity_type: string, target_entity_id: string}>}
     */
    private function normalizeDate(CustomFieldDefinition $definition, mixed $rawValue): array
    {
        if (! is_string($rawValue) || preg_match(self::DATE_ONLY_PATTERN, trim($rawValue)) !== 1) {
            throw $this->invalidType($definition, 'ISO date YYYY-MM-DD');
        }

        $dateStr = trim($rawValue);
        $utc = new DateTimeZone('UTC');
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $dateStr, $utc);
        if ($parsed === false || $parsed->format('Y-m-d') !== $dateStr) {
            throw $this->invalidType($definition, 'valid ISO date YYYY-MM-DD');
        }

        $tsIso = $dateStr.'T00:00:00+00:00';
        $entries = [];
        if ($definition->isIndexed) {
            $row = $this->emptyIndexRow($definition->fieldUid, 0);
            $row['val_ts'] = $tsIso;
            $entries[] = $row;
        }

        return [
            'canonical_value' => $dateStr,
            'index_entries' => $entries,
            'unique_hash_hex' => $definition->isUnique
                ? self::hashNormalizedString('date:'.$dateStr)
                : null,
            'entity_refs' => [],
        ];
    }

    /**
     * @return array{canonical_value: string, index_entries: list<array<string, mixed>>, unique_hash_hex: ?string, entity_refs: list<array{field_uid: string, target_entity_type: string, target_entity_id: string}>}
     */
    private function normalizeDateTime(CustomFieldDefinition $definition, mixed $rawValue): array
    {
        if (! is_string($rawValue) || preg_match(self::ATOM_PATTERN, trim($rawValue)) !== 1) {
            throw $this->invalidType($definition, 'RFC 3339 datetime');
        }

        $rawStr = trim($rawValue);
        try {
            $parsed = new DateTimeImmutable($rawStr);
        } catch (\Throwable) {
            throw $this->invalidType($definition, 'valid RFC 3339 datetime');
        }

        $utcIso = $parsed->setTimezone(new DateTimeZone('UTC'))->format(DateTimeInterface::ATOM);
        $entries = [];
        if ($definition->isIndexed) {
            $row = $this->emptyIndexRow($definition->fieldUid, 0);
            $row['val_ts'] = $utcIso;
            $entries[] = $row;
        }

        return [
            'canonical_value' => $utcIso,
            'index_entries' => $entries,
            'unique_hash_hex' => $definition->isUnique
                ? self::hashNormalizedString('datetime:'.$utcIso)
                : null,
            'entity_refs' => [],
        ];
    }

    /**
     * @return array{canonical_value: array{start: string, end: string}, index_entries: list<array<string, mixed>>, unique_hash_hex: ?string, entity_refs: list<array{field_uid: string, target_entity_type: string, target_entity_id: string}>}
     */
    private function normalizeDateRange(CustomFieldDefinition $definition, mixed $rawValue): array
    {
        if (! is_array($rawValue) || ! is_string($rawValue['start'] ?? null) || ! is_string($rawValue['end'] ?? null)) {
            throw $this->invalidType($definition, 'date_range {start: iso, end: iso}');
        }

        try {
            $range = new DateRangeValue(trim($rawValue['start']), trim($rawValue['end']));
        } catch (InvalidArgumentException $e) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'smart_process.invalid_date_range',
                detail: $e->getMessage(),
                previous: $e,
            );
        }

        $utc = new DateTimeZone('UTC');
        $startIso = $range->start()->setTimezone($utc)->format(DateTimeInterface::ATOM);
        $endIso = $range->end()->setTimezone($utc)->format(DateTimeInterface::ATOM);
        $pgRange = sprintf('[%s,%s]', $startIso, $endIso);

        $entries = [];
        if ($definition->isIndexed) {
            $row = $this->emptyIndexRow($definition->fieldUid, 0);
            $row['val_range'] = $pgRange;
            $entries[] = $row;
        }

        return [
            'canonical_value' => ['start' => $startIso, 'end' => $endIso],
            'index_entries' => $entries,
            'unique_hash_hex' => $definition->isUnique
                ? self::hashNormalizedString('date_range:'.$pgRange)
                : null,
            'entity_refs' => [],
        ];
    }

    /**
     * @return array{canonical_value: string, index_entries: list<array<string, mixed>>, unique_hash_hex: ?string, entity_refs: list<array{field_uid: string, target_entity_type: string, target_entity_id: string}>}
     */
    private function normalizeEnumSingle(CustomFieldDefinition $definition, mixed $rawValue): array
    {
        if (! is_string($rawValue) || trim($rawValue) === '') {
            throw $this->invalidType($definition, 'non-empty enum option key');
        }

        $key = self::canonicalizeText($rawValue);
        $this->assertAllowedEnumOption($definition, $key);

        $entries = [];
        if ($definition->isIndexed) {
            $row = $this->emptyIndexRow($definition->fieldUid, 0);
            $row['val_text'] = $key;
            $entries[] = $row;
        }

        return [
            'canonical_value' => $key,
            'index_entries' => $entries,
            'unique_hash_hex' => $definition->isUnique
                ? self::hashNormalizedString('enum:'.$key)
                : null,
            'entity_refs' => [],
        ];
    }

    /**
     * @return array{canonical_value: list<string>, index_entries: list<array<string, mixed>>, unique_hash_hex: null, entity_refs: list<array{field_uid: string, target_entity_type: string, target_entity_id: string}>}
     */
    private function normalizeEnumMulti(CustomFieldDefinition $definition, mixed $rawValue): array
    {
        if (! is_array($rawValue) || ! array_is_list($rawValue)) {
            throw $this->invalidType($definition, 'list of enum option keys');
        }

        $keys = [];
        $seen = [];
        foreach ($rawValue as $item) {
            if (! is_string($item) || trim($item) === '') {
                throw $this->invalidType($definition, 'list of non-empty enum option keys');
            }
            $key = self::canonicalizeText($item);
            $this->assertAllowedEnumOption($definition, $key);
            if (! isset($seen[$key])) {
                $seen[$key] = true;
                $keys[] = $key;
            }
        }

        if ($definition->isRequired && $keys === []) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'smart_process.required_field_missing',
                detail: sprintf('Required enum_multi field "%s" must have at least one option.', $definition->fieldUid),
            );
        }

        $entries = [];
        if ($definition->isIndexed) {
            foreach ($keys as $ord => $key) {
                $row = $this->emptyIndexRow($definition->fieldUid, $ord);
                $row['val_text'] = $key;
                $entries[] = $row;
            }
        }

        return [
            'canonical_value' => $keys,
            'index_entries' => $entries,
            'unique_hash_hex' => null,
            'entity_refs' => [],
        ];
    }

    /**
     * @return array{canonical_value: string, index_entries: list<array<string, mixed>>, unique_hash_hex: ?string, entity_refs: list<array{field_uid: string, target_entity_type: string, target_entity_id: string}>}
     */
    private function normalizeUuidRef(CustomFieldDefinition $definition, mixed $rawValue): array
    {
        if (! is_string($rawValue) || preg_match(self::UUID_PATTERN, trim($rawValue)) !== 1) {
            throw $this->invalidType($definition, 'UUID');
        }

        $uuid = strtolower(trim($rawValue));
        $entries = [];
        if ($definition->isIndexed) {
            $row = $this->emptyIndexRow($definition->fieldUid, 0);
            $row['val_uuid'] = $uuid;
            $entries[] = $row;
        }

        return [
            'canonical_value' => $uuid,
            'index_entries' => $entries,
            'unique_hash_hex' => $definition->isUnique
                ? self::hashNormalizedString($definition->fieldType.':'.$uuid)
                : null,
            'entity_refs' => [],
        ];
    }

    /**
     * @return array{canonical_value: array{entity_type: string, entity_id: string}, index_entries: list<array<string, mixed>>, unique_hash_hex: ?string, entity_refs: list<array{field_uid: string, target_entity_type: string, target_entity_id: string}>}
     */
    private function normalizeEntityRef(CustomFieldDefinition $definition, mixed $rawValue): array
    {
        if (! is_array($rawValue)
            || ! is_string($rawValue['entity_type'] ?? null)
            || ! is_string($rawValue['entity_id'] ?? null)) {
            throw $this->invalidType($definition, 'entity_ref {entity_type: string, entity_id: uuid}');
        }

        $entityTypeStr = trim($rawValue['entity_type']);
        try {
            $typeKey = EntityTypeKey::fromString($entityTypeStr);
        } catch (InvalidArgumentException $e) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'smart_process.invalid_entity_ref',
                detail: $e->getMessage(),
                previous: $e,
            );
        }

        $entityId = strtolower(trim($rawValue['entity_id']));
        if (preg_match(self::UUID_PATTERN, $entityId) !== 1) {
            throw $this->invalidType($definition, 'valid UUID entity_id');
        }

        $entries = [];
        if ($definition->isIndexed) {
            $row = $this->emptyIndexRow($definition->fieldUid, 0);
            $row['val_uuid'] = $entityId;
            $entries[] = $row;
        }

        return [
            'canonical_value' => [
                'entity_type' => $typeKey->value,
                'entity_id' => $entityId,
            ],
            'index_entries' => $entries,
            'unique_hash_hex' => $definition->isUnique
                ? self::hashNormalizedString(sprintf('entity_ref:%s:%s', $typeKey->value, $entityId))
                : null,
            'entity_refs' => [[
                'field_uid' => $definition->fieldUid,
                'target_entity_type' => $typeKey->value,
                'target_entity_id' => $entityId,
            ]],
        ];
    }

    /**
     * `vaulter_file` strictly stores a node UUID or `urn:flex:file:<uuid>` (never raw bytes / base64 blobs).
     *
     * @return array{canonical_value: string, index_entries: list<array<string, mixed>>, unique_hash_hex: ?string, entity_refs: list<array{field_uid: string, target_entity_type: string, target_entity_id: string}>}
     */
    private function normalizeVaulterFile(CustomFieldDefinition $definition, mixed $rawValue): array
    {
        if (! is_string($rawValue)) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'smart_process.vaulter_file_ref_only',
                detail: sprintf('vaulter_file field "%s" must be a Vaulter node UUID or urn:flex:file:<uuid> (no inline blobs).', $definition->fieldUid),
            );
        }

        $trimmed = trim($rawValue);
        if (str_starts_with(strtolower($trimmed), 'data:') || strlen($trimmed) > 128) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'smart_process.vaulter_file_ref_only',
                detail: sprintf('vaulter_file field "%s" forbids inline blobs or data URIs; store only node UUID/URN.', $definition->fieldUid),
            );
        }

        $uuid = null;
        if (preg_match(self::UUID_PATTERN, $trimmed) === 1) {
            $uuid = strtolower($trimmed);
        } elseif (preg_match(self::VAULTER_URN_PATTERN, $trimmed, $m) === 1) {
            $uuid = strtolower($m[1]);
        }

        if ($uuid === null) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'smart_process.vaulter_file_ref_only',
                detail: sprintf('vaulter_file field "%s" must be a valid UUID or urn:flex:file:<uuid>.', $definition->fieldUid),
            );
        }

        $urn = 'urn:flex:file:'.$uuid;
        $entries = [];
        if ($definition->isIndexed) {
            $row = $this->emptyIndexRow($definition->fieldUid, 0);
            $row['val_uuid'] = $uuid;
            $entries[] = $row;
        }

        return [
            'canonical_value' => $urn,
            'index_entries' => $entries,
            'unique_hash_hex' => $definition->isUnique
                ? self::hashNormalizedString('vaulter_file:'.$uuid)
                : null,
            'entity_refs' => [],
        ];
    }

    private function assertAllowedEnumOption(CustomFieldDefinition $definition, string $optionKey): void
    {
        if ($definition->options === []) {
            return;
        }

        foreach ($definition->options as $opt) {
            if (self::canonicalizeText($opt['option_key']) === $optionKey) {
                return;
            }
        }

        throw new DomainProblem(
            category: ProblemCategory::Validation,
            errorCode: 'smart_process.invalid_enum_option',
            detail: sprintf('Option "%s" is not defined for field "%s".', $optionKey, $definition->fieldUid),
        );
    }

    /**
     * @return array{
     *     field_uid: string,
     *     array_ord: int,
     *     val_text: ?string,
     *     val_num: ?int,
     *     val_decimal: ?string,
     *     currency_code: ?string,
     *     val_ts: ?string,
     *     val_range: ?string,
     *     val_uuid: ?string,
     *     val_bool: ?bool
     * }
     */
    private function emptyIndexRow(string $fieldUid, int $arrayOrd): array
    {
        return [
            'field_uid' => $fieldUid,
            'array_ord' => $arrayOrd,
            'val_text' => null,
            'val_num' => null,
            'val_decimal' => null,
            'currency_code' => null,
            'val_ts' => null,
            'val_range' => null,
            'val_uuid' => null,
            'val_bool' => null,
        ];
    }

    private function invalidType(CustomFieldDefinition $definition, string $expected): DomainProblem
    {
        return new DomainProblem(
            category: ProblemCategory::Validation,
            errorCode: 'smart_process.invalid_field_value',
            detail: sprintf(
                'Custom field "%s" (%s) expects %s.',
                $definition->fieldSlug,
                $definition->fieldType,
                $expected,
            ),
        );
    }
}
