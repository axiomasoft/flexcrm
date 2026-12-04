<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Application\Services;

use FlexCrm\Modules\Access\Contracts\FieldPolicyEnforcer;
use FlexCrm\Modules\Access\Contracts\FieldPolicyMode;
use FlexCrm\Modules\Access\Contracts\ResolvedFieldPolicy;
use FlexCrm\Modules\VerticalHost\Domain\Entities\InstalledApp;

/**
 * 4-contour FLS + 152-FZ PII projector applied before outbound webhooks or partner SDUI responses leave CRM:
 * - Enforces `FieldPolicyEnforcer::projectRead()` (strips `Hidden` fields recursively, masks `Masked`).
 * - When `pii_policy !== 'certified_ru_processor_dpa'`, forcibly redacts all 152-ФЗ PII fields
 *   (`contains_152fz_pii`: FIO, personal phones, personal emails, 12-digit INN, SNILS, passports).
 */
final readonly class ExternalPayloadFlsProjector
{
    public const string REDACTED_152FZ_MARKER = '[REDACTED_152FZ]';

    /** @var list<string> */
    private const array DEFAULT_152FZ_PII_FIELD_NAMES = [
        'fio',
        'full_name',
        'first_name',
        'last_name',
        'middle_name',
        'patronymic',
        'phone',
        'phone_number',
        'mobile',
        'mobile_phone',
        'email',
        'personal_email',
        'inn_12',
        'person_inn',
        'individual_inn',
        'snils',
        'passport',
        'passport_series',
        'passport_number',
        'birth_date',
        'home_address',
    ];

    public function __construct(
        private FieldPolicyEnforcer $fieldPolicyEnforcer,
    ) {}

    /**
     * Projects an outbound/inbound payload through 4-contour FLS + 152-ФЗ PII policy for `$app`.
     *
     * @param array<string, mixed> $payload
     * @param list<string> $piiAnnotatedFields Field names/dot-paths explicitly flagged `contains_152fz_pii`
     * @return array<string, mixed>
     */
    #[\NoDiscard]
    public function projectForExternalApp(
        InstalledApp $app,
        array $payload,
        ?ResolvedFieldPolicy $fieldPolicy = null,
        array $piiAnnotatedFields = [],
    ): array {
        $externalRuntime = is_array($app->manifestSnapshot['external_runtime'] ?? null)
            ? $app->manifestSnapshot['external_runtime']
            : [];
        $piiPolicy = (string) ($externalRuntime['pii_policy'] ?? ExternalAppSecurityPolicyEvaluator::PII_MASK_STRICT_152FZ);

        return $this->project(
            payload: $payload,
            fieldPolicy: $fieldPolicy,
            piiPolicy: $piiPolicy,
            piiAnnotatedFields: $piiAnnotatedFields,
            trustTier: $app->trustTier,
        );
    }

    /**
     * @param array<string, mixed> $payload
     * @param list<string> $piiAnnotatedFields
     * @return array<string, mixed>
     */
    #[\NoDiscard]
    public function project(
        array $payload,
        ?ResolvedFieldPolicy $fieldPolicy,
        string $piiPolicy,
        array $piiAnnotatedFields = [],
        string $trustTier = 'verified_partner',
    ): array {
        $projected = $payload;
        if ($fieldPolicy !== null) {
            /** @var array<string, mixed> $projected */
            $projected = $this->applyFlsRecursively($projected, $fieldPolicy);
        }

        $allowRawPii = $piiPolicy === ExternalAppSecurityPolicyEvaluator::PII_CERTIFIED_RU_DPA
            && $trustTier !== 'verified_partner';

        if (! $allowRawPii) {
            $stripCompletely = $piiPolicy === ExternalAppSecurityPolicyEvaluator::PII_DENY_FIELDS;
            $annotatedLookup = [];
            foreach ($piiAnnotatedFields as $field) {
                $annotatedLookup[strtolower(trim($field))] = true;
            }
            /** @var array<string, mixed> $projected */
            $projected = $this->redact152FzPii($projected, $annotatedLookup, '', $stripCompletely);
        }

        return $projected;
    }

    /**
     * @param array<array-key, mixed> $node
     * @return array<array-key, mixed>
     */
    private function applyFlsRecursively(
        array $node,
        ResolvedFieldPolicy $policy,
        bool $allowListScalars = false,
    ): array {
        if (array_is_list($node)) {
            $projectedList = [];
            foreach ($node as $item) {
                if (! is_array($item)) {
                    if ($allowListScalars) {
                        $projectedList[] = $item;
                    }
                    continue;
                }

                $projectedItem = $this->applyFlsRecursively($item, $policy, $allowListScalars);
                if ($projectedItem === [] && ! $allowListScalars) {
                    continue;
                }
                $projectedList[] = $projectedItem;
            }

            return $projectedList;
        }

        /** @var array<string, mixed> $assocNode */
        $assocNode = $node;
        $projected = $this->fieldPolicyEnforcer->projectRead($policy, $assocNode);

        foreach ($assocNode as $key => $value) {
            $strKey = (string) $key;
            if (! is_array($value)) {
                continue;
            }

            $ruleMode = $policy->rules[$strKey]['mode'] ?? null;
            if ($ruleMode === FieldPolicyMode::Masked) {
                continue;
            }
            if ($ruleMode === FieldPolicyMode::Hidden) {
                unset($projected[$strKey]);
                continue;
            }
            if ($policy->hasChildren($strKey)) {
                continue;
            }

            $childAllowListScalars = $ruleMode === FieldPolicyMode::ReadOnly
                || $ruleMode === FieldPolicyMode::ReadWrite;
            $projectedChild = $this->applyFlsRecursively($value, $policy, $childAllowListScalars);
            if ($projectedChild !== [] || $childAllowListScalars) {
                $projected[$strKey] = $projectedChild;
            } else {
                unset($projected[$strKey]);
            }
        }

        return $projected;
    }

    /**
     * @param array<array-key, mixed> $node
     * @param array<string, true> $annotatedLookup
     * @return array<array-key, mixed>
     */
    private function redact152FzPii(
        array $node,
        array $annotatedLookup,
        string $prefix,
        bool $stripCompletely,
    ): array {
        if (array_is_list($node)) {
            $listOut = [];
            foreach ($node as $item) {
                $listOut[] = is_array($item)
                    ? $this->redact152FzPii($item, $annotatedLookup, $prefix, $stripCompletely)
                    : $item;
            }

            return $listOut;
        }

        if (($node['contains_152fz_pii'] ?? false) === true) {
            if ($stripCompletely) {
                return [];
            }

            $out = [];
            foreach ($node as $k => $v) {
                $out[$k] = $k === 'contains_152fz_pii' ? true : self::REDACTED_152FZ_MARKER;
            }

            return $out;
        }

        $out = [];
        foreach ($node as $key => $value) {
            $strKey = (string) $key;
            $lowerKey = strtolower($strKey);
            $dotPath = $prefix === '' ? $lowerKey : $prefix.'.'.$lowerKey;

            $isPiiField = isset($annotatedLookup[$lowerKey])
                || isset($annotatedLookup[$dotPath])
                || in_array($lowerKey, self::DEFAULT_152FZ_PII_FIELD_NAMES, true)
                || $this->isPersonalInnFieldValue($lowerKey, $value)
                || $this->isSnilsFormattedValue($value);

            if ($isPiiField) {
                if ($stripCompletely) {
                    continue;
                }
                $out[$strKey] = self::REDACTED_152FZ_MARKER;
                continue;
            }

            if (is_array($value)) {
                $redactedChild = $this->redact152FzPii($value, $annotatedLookup, $dotPath, $stripCompletely);
                if ($stripCompletely && $redactedChild === [] && ($value['contains_152fz_pii'] ?? false) === true) {
                    continue;
                }
                $out[$strKey] = $redactedChild;
                continue;
            }

            $out[$strKey] = $value;
        }

        return $out;
    }

    private function isPersonalInnFieldValue(string $lowerKey, mixed $value): bool
    {
        if (! is_string($value)) {
            return false;
        }

        // 10-digit corporate INN (`company_inn` / `inn`) remains open per ADR-N32; 12-digit personal INN is PII.
        return ($lowerKey === 'inn' || str_ends_with($lowerKey, '_inn'))
            && preg_match('/\A\d{12}\z/', trim($value)) === 1;
    }

    private function isSnilsFormattedValue(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A\d{3}-\d{3}-\d{3}[ -]\d{2}\z/', trim($value)) === 1;
    }
}
