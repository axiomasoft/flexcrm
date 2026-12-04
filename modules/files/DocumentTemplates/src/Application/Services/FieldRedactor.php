<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentTemplates\Application\Services;

use BackedEnum;
use Closure;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\DocumentTemplates\Domain\Problems\DocumentTemplatesProblems;
use JsonException;

/**
 * 4-contour FLS pre-redaction barrier for DocumentTemplates payloads before Typst `--input payload=...`
 * or OOXML variable substitution (`ADR-N19`, `S11`).
 *
 * - `Hidden` fields: recursively stripped (never `null`) and forbidden in explicit template variable requests.
 * - `Masked` fields: irreversibly masked via deterministic mask strategies (`email_domain`, `phone_last4`, `last3`, `***`).
 * - `ReadOnly` / `ReadWrite` fields: preserved cleanly.
 */
final readonly class FieldRedactor
{
    /** @var list<string> */
    private const array MANDATORY_SYSTEM_VISIBLE_FIELDS = ['id', 'entity_type', 'updated_at', 'version'];

    /** @var list<string> */
    private const array STRUCTURAL_CONTAINERS = [
        'custom_fields',
        'summary',
        'entity_summary',
        'redacted_badge',
        'items',
        'data',
        'record',
        'records',
        'attributes',
        'lines',
        'rows',
        'header',
        'seller',
        'buyer',
        'signer',
    ];

    /**
     * @param ?Closure(string, array<array-key, mixed>, array<string, mixed>, bool, bool): array<array-key, mixed> $externalEnforcer
     */
    public function __construct(
        private ?Closure $externalEnforcer = null,
    ) {}

    /**
     * Redacts an entity payload using the active FLS policy before passing data to Typst or OOXML.
     *
     * @param array<array-key, mixed> $payload
     * @param array<string, mixed> $flsPolicy
     * @param list<string> $requestedFields
     * @return array<array-key, mixed>
     */
    #[\NoDiscard]
    public function redactPayload(
        string $entityType,
        array $payload,
        array $flsPolicy,
        array $requestedFields = [],
    ): array {
        if (trim($entityType) === '') {
            throw DocumentTemplatesProblems::fromCode('invalid_render_request', 422, 'Entity type must not be empty for FLS redaction.');
        }

        $normalized = $this->normalizePolicy($flsPolicy);
        $this->assertTemplateVariablesAllowed($requestedFields, $normalized);

        if ($this->externalEnforcer !== null) {
            /** @var array<array-key, mixed> $delegated */
            $delegated = ($this->externalEnforcer)($entityType, $payload, $flsPolicy, true, false);

            return $this->stripAnyRemainingHidden($delegated, $normalized, '', true);
        }

        $sanitized = $this->sanitizeNode($payload, $normalized, '');

        return $this->stripAnyRemainingHidden($sanitized, $normalized, '', false);
    }

    /**
     * Redacts payload and encodes deterministic JSON string for Typst `--input payload=...`.
     *
     * @param array<array-key, mixed> $payload
     * @param array<string, mixed> $flsPolicy
     * @param list<string> $requestedFields
     */
    #[\NoDiscard]
    public function encodeTypstPayloadInput(
        string $entityType,
        array $payload,
        array $flsPolicy,
        array $requestedFields = [],
    ): string {
        $redacted = $this->redactPayload($entityType, $payload, $flsPolicy, $requestedFields);

        try {
            return json_encode(
                $redacted,
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
            );
        } catch (JsonException $e) {
            throw DocumentTemplatesProblems::fromCode('invalid_render_request', 422, 'Unable to serialize redacted Typst payload: '.$e->getMessage());
        }
    }

    /**
     * Fails closed with 403 if a caller or template explicitly asks to inject an FLS-hidden field.
     *
     * @param list<string> $variableNames
     * @param array<string, mixed> $flsPolicyOrNormalized
     */
    public function assertTemplateVariablesAllowed(array $variableNames, array $flsPolicyOrNormalized): void
    {
        $normalized = $this->ensureNormalizedPolicy($flsPolicyOrNormalized);

        foreach ($variableNames as $fieldKey) {
            if (! is_string($fieldKey) || trim($fieldKey) === '') {
                continue;
            }
            if ($this->resolveMode($fieldKey, $normalized) === 'hidden') {
                throw new DomainProblem(
                    category: ProblemCategory::Authorization,
                    errorCode: 'templates.fls_hidden_field_forbidden',
                    detail: sprintf('Template reference to FLS-hidden field "%s" is forbidden.', $fieldKey),
                    context: ['field' => $fieldKey],
                );
            }
        }
    }

    /**
     * @param array<string, mixed> $policy
     * @return array<string, array{mode: string, mask_pattern: ?string}>
     */
    private function normalizePolicy(array $policy): array
    {
        $rules = [];
        foreach ($policy as $field => $spec) {
            $rules[(string) $field] = $this->parseRule($spec);
        }

        // Parent-restricted inheritance: if an ancestor is hidden or masked, descendants become hidden.
        foreach (array_keys($rules) as $field) {
            $segments = explode('.', $field);
            array_pop($segments);
            while ($segments !== []) {
                $parent = implode('.', $segments);
                if (isset($rules[$parent]) && $this->modeRank($rules[$parent]['mode']) < 2) {
                    $rules[$field] = ['mode' => 'hidden', 'mask_pattern' => null];
                    break;
                }
                array_pop($segments);
            }
        }

        return $rules;
    }

    /**
     * @param array<string, mixed> $policy
     * @return array<string, array{mode: string, mask_pattern: ?string}>
     */
    private function ensureNormalizedPolicy(array $policy): array
    {
        if ($policy === []) {
            return [];
        }

        $out = [];
        foreach ($policy as $key => $value) {
            if (! is_array($value) || ! isset($value['mode']) || ! is_string($value['mode']) || ! array_key_exists('mask_pattern', $value)) {
                return $this->normalizePolicy($policy);
            }
            $mask = $value['mask_pattern'];
            if ($mask !== null && ! is_string($mask)) {
                return $this->normalizePolicy($policy);
            }
            $out[(string) $key] = [
                'mode' => $value['mode'],
                'mask_pattern' => $mask,
            ];
        }

        return $out;
    }

    /**
     * @return array{mode: string, mask_pattern: ?string}
     */
    private function parseRule(mixed $spec): array
    {
        $rawMode = 'hidden';
        $maskPattern = null;

        if ($spec instanceof BackedEnum) {
            $rawMode = (string) $spec->value;
        } elseif (is_string($spec)) {
            $rawMode = $spec;
        } elseif (is_array($spec)) {
            $modeCandidate = $spec['mode'] ?? 'hidden';
            $rawMode = $modeCandidate instanceof BackedEnum
                ? (string) $modeCandidate->value
                : (is_string($modeCandidate) ? $modeCandidate : 'hidden');
            $maskCandidate = $spec['mask_pattern'] ?? $spec['mask_strategy'] ?? $spec['mask'] ?? null;
            $maskPattern = is_string($maskCandidate) && $maskCandidate !== '' ? $maskCandidate : null;
        }

        $normalizedMode = match (strtolower(trim($rawMode))) {
            'read_write', 'readwrite', 'rw' => 'read_write',
            'read_only', 'readonly', 'ro' => 'read_only',
            'masked', 'mask' => 'masked',
            default => 'hidden',
        };

        return [
            'mode' => $normalizedMode,
            'mask_pattern' => $maskPattern,
        ];
    }

    /**
     * @param array<string, array{mode: string, mask_pattern: ?string}> $normalized
     */
    private function resolveMode(string $fieldKey, array $normalized): string
    {
        if (str_contains($fieldKey, '.')) {
            $segments = explode('.', $fieldKey);
            array_pop($segments);
            while ($segments !== []) {
                $parent = implode('.', $segments);
                if (isset($normalized[$parent]) && $this->modeRank($normalized[$parent]['mode']) < 2) {
                    return 'hidden';
                }
                array_pop($segments);
            }
        }

        if (isset($normalized[$fieldKey])) {
            return $normalized[$fieldKey]['mode'];
        }

        if (in_array($fieldKey, self::MANDATORY_SYSTEM_VISIBLE_FIELDS, true)) {
            return 'read_only';
        }

        return 'hidden';
    }

    private function modeRank(string $mode): int
    {
        return match ($mode) {
            'read_write' => 3,
            'read_only' => 2,
            'masked' => 1,
            default => 0,
        };
    }

    /**
     * @param array<array-key, mixed> $node
     * @param array<string, array{mode: string, mask_pattern: ?string}> $normalized
     * @return array<array-key, mixed>
     */
    private function sanitizeNode(array $node, array $normalized, string $prefix): array
    {
        $isList = array_is_list($node);
        $output = [];

        foreach ($node as $key => $value) {
            if (is_int($key)) {
                $output[] = is_array($value)
                    ? $this->sanitizeNode($value, $normalized, $prefix)
                    : $value;
                continue;
            }

            $keyStr = (string) $key;
            $fullPath = $prefix === '' ? $keyStr : $prefix.'.'.$keyStr;
            $hasExplicitFull = array_key_exists($fullPath, $normalized);
            $hasExplicitLeaf = $prefix !== '' && array_key_exists($keyStr, $normalized);

            if (is_array($value)) {
                if ($hasExplicitFull && $normalized[$fullPath]['mode'] === 'hidden') {
                    continue;
                }

                if ($hasExplicitFull && $normalized[$fullPath]['mode'] === 'masked') {
                    $output[$keyStr] = $this->maskValue($value, $normalized[$fullPath]['mask_pattern'], $keyStr);
                    continue;
                }

                $isRecordCollection = $value !== [] && array_is_list($value) && $this->containsStructuredEntries($value);
                $isNestedMap = $value !== [] && ! array_is_list($value);

                if ($isRecordCollection || $isNestedMap) {
                    $childPrefix = $isRecordCollection ? '' : $fullPath;
                    $sanitizedChildren = $this->sanitizeNode($value, $normalized, $childPrefix);
                    if ($sanitizedChildren !== [] || $hasExplicitFull) {
                        $output[$keyStr] = $sanitizedChildren;
                    }
                    continue;
                }
            }

            $mode = $this->resolveNodeMode($fullPath, $keyStr, $normalized, $hasExplicitFull, $hasExplicitLeaf);
            if ($mode === 'hidden') {
                continue;
            }

            if ($mode === 'masked') {
                $resolvedKey = $hasExplicitFull ? $fullPath : ($hasExplicitLeaf ? $keyStr : $fullPath);
                $pattern = $normalized[$resolvedKey]['mask_pattern'] ?? null;
                $output[$keyStr] = $this->maskValue($value, $pattern, $keyStr);
                continue;
            }

            $output[$keyStr] = $value;
        }

        return $isList ? array_values($output) : $output;
    }

    /**
     * Defense-in-depth pass guaranteeing no `Hidden` key ever survives even when delegated.
     *
     * @param array<array-key, mixed> $node
     * @param array<string, array{mode: string, mask_pattern: ?string}> $normalized
     * @return array<array-key, mixed>
     */
    private function stripAnyRemainingHidden(array $node, array $normalized, string $prefix, bool $applyMask = true): array
    {
        $isList = array_is_list($node);
        $out = [];

        foreach ($node as $k => $v) {
            if (is_int($k)) {
                $out[] = is_array($v) ? $this->stripAnyRemainingHidden($v, $normalized, $prefix, $applyMask) : $v;
                continue;
            }

            $keyStr = (string) $k;
            $fullPath = $prefix === '' ? $keyStr : $prefix.'.'.$keyStr;
            $hasExplicitFull = array_key_exists($fullPath, $normalized);
            $hasExplicitLeaf = $prefix !== '' && array_key_exists($keyStr, $normalized);
            $mode = $this->resolveNodeMode($fullPath, $keyStr, $normalized, $hasExplicitFull, $hasExplicitLeaf);

            if ($mode === 'hidden' && ! (is_array($v) && ($this->hasChildRules($fullPath, $normalized) || $this->isStructuralContainer($keyStr, $fullPath, $normalized)))) {
                continue;
            }

            if ($applyMask && $mode === 'masked') {
                $resolvedKey = $hasExplicitFull ? $fullPath : ($hasExplicitLeaf ? $keyStr : $fullPath);
                $pattern = $normalized[$resolvedKey]['mask_pattern'] ?? null;
                $out[$keyStr] = $this->maskValue($v, $pattern, $keyStr);
                continue;
            }

            if (is_array($v)) {
                $childPrefix = array_is_list($v) && $this->containsStructuredEntries($v) ? '' : $fullPath;
                $out[$keyStr] = $this->stripAnyRemainingHidden($v, $normalized, $childPrefix, $applyMask);
            } else {
                $out[$keyStr] = $v;
            }
        }

        return $isList ? array_values($out) : $out;
    }

    /**
     * @param array<string, array{mode: string, mask_pattern: ?string}> $normalized
     */
    private function resolveNodeMode(
        string $fullPath,
        string $leafKey,
        array $normalized,
        bool $hasExplicitFull,
        bool $hasExplicitLeaf,
    ): string {
        if (str_contains($fullPath, '.')) {
            $segments = explode('.', $fullPath);
            array_pop($segments);
            while ($segments !== []) {
                $parent = implode('.', $segments);
                if (isset($normalized[$parent]) && $this->modeRank($normalized[$parent]['mode']) < 2) {
                    return 'hidden';
                }
                array_pop($segments);
            }
        }

        if ($hasExplicitFull) {
            return $normalized[$fullPath]['mode'];
        }

        if ($hasExplicitLeaf) {
            return $normalized[$leafKey]['mode'];
        }

        if (in_array($leafKey, self::MANDATORY_SYSTEM_VISIBLE_FIELDS, true)) {
            return 'read_only';
        }

        return 'hidden';
    }

    /**
     * @param array<string, array{mode: string, mask_pattern: ?string}> $normalized
     */
    private function hasChildRules(string $prefix, array $normalized): bool
    {
        $needle = $prefix.'.';
        foreach (array_keys($normalized) as $key) {
            if (str_starts_with($key, $needle)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, array{mode: string, mask_pattern: ?string}> $normalized
     */
    private function isStructuralContainer(string $leafKey, string $fullPath, array $normalized): bool
    {
        if (in_array($leafKey, self::STRUCTURAL_CONTAINERS, true)) {
            return ! isset($normalized[$fullPath]) || $this->modeRank($normalized[$fullPath]['mode']) >= 2;
        }

        return false;
    }

    /**
     * @param list<mixed> $items
     */
    private function containsStructuredEntries(array $items): bool
    {
        foreach ($items as $item) {
            if (is_array($item)) {
                return true;
            }
        }

        return false;
    }

    private function maskValue(mixed $value, ?string $pattern, string $fieldKey): ?string
    {
        if ($value === null) {
            return null;
        }

        if (! is_string($value) && ! is_int($value)) {
            return '***';
        }

        $str = (string) $value;
        $strategy = $pattern ?? '';

        if ($strategy === 'email_domain' || (str_contains($fieldKey, 'email') && str_contains($str, '@'))) {
            if (preg_match('/\A[^@\s]+@([a-z0-9.-]+)\z/i', $str, $parts) === 1) {
                return '***@'.strtolower($parts[1]);
            }

            return '***';
        }

        if ($strategy === 'phone_last4' || str_contains($fieldKey, 'phone')) {
            $digits = preg_replace('/[^0-9]/', '', $str) ?? '';

            return strlen($digits) > 4 ? '***'.substr($digits, -4) : '***';
        }

        if ($strategy === 'last3' || $strategy === 'last4') {
            $len = $strategy === 'last4' ? 4 : 3;
            if (function_exists('mb_strlen') && function_exists('mb_substr')) {
                return mb_strlen($str, 'UTF-8') > $len ? '***'.mb_substr($str, -$len, null, 'UTF-8') : '***';
            }

            return strlen($str) > $len ? '***'.substr($str, -$len) : '***';
        }

        if (str_starts_with($strategy, 'last:')) {
            $keep = max(1, min(6, (int) substr($strategy, 5)));

            return strlen($str) > $keep ? '***'.substr($str, -$keep) : '***';
        }

        return strlen($str) > 4 ? substr($str, 0, 2).'***'.substr($str, -2) : '***';
    }
}
