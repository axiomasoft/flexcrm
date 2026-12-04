<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Presentation;

use FlexChassis\Kernel\Json\DuplicateJsonKeyException;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Access\Contracts\FieldPolicyEnforcer;
use FlexCrm\Modules\Access\Contracts\FieldPolicyMode;
use FlexCrm\Modules\Access\Contracts\ResolvedFieldPolicy;
use FlexCrm\Modules\VerticalHost\Application\Services\ExternalPayloadFlsProjector;
use JsonException;

/**
 * Sanitizes declarative SDUI payloads returned by verticals and external apps:
 * - Rejects duplicate JSON keys and floating-point numbers via RFC 8785 JCS (S02).
 * - Strips executable event handlers, forbidden SDUI component types (`iframe`, `script`, `raw_html`, `embed`),
 *   and dangerous URI schemes (`javascript:`, `data:`, `vbscript:`).
 * - Enforces 4-contour field-level security (FLS) projection via `FieldPolicyEnforcer::projectRead()`
 *   and 152-ФЗ PII redaction via `ExternalPayloadFlsProjector` for untrusted partners.
 */
final readonly class SduiPayloadSanitizer
{
    private const array FORBIDDEN_KEYS = [
        'dangerouslySetInnerHTML',
        'rawHtml',
        'innerHTML',
        'script',
    ];

    private const array FORBIDDEN_COMPONENT_TYPES = [
        'iframe',
        'script',
        'html',
        'raw_html',
        'custom_html',
        'embed',
        'object',
        'webview',
        'web_view',
    ];

    private const array ALLOWED_COMPONENT_TYPES = [
        'card',
        'balance_card',
        'text',
        'heading',
        'badge',
        'metric',
        'stat',
        'row',
        'column',
        'stack',
        'list',
        'table',
        'button',
        'link',
        'divider',
        'kv',
        'alert',
        'progress',
        'tabs',
        'tab',
    ];

    public function __construct(
        private FieldPolicyEnforcer $fieldPolicyEnforcer,
        private JcsCanonicalizer $canonicalizer = new JcsCanonicalizer(),
    ) {}

    /**
     * Strict SDUI sanitization (throws `vertical_host.unsafe_sdui_uri` on dangerous URI schemes).
     *
     * @param array<string, mixed>|string $rawPayload
     */
    #[\NoDiscard]
    public function sanitize(array|string $rawPayload, ?ResolvedFieldPolicy $fieldPolicy = null): string
    {
        return $this->sanitizeInternal(
            rawPayload: $rawPayload,
            fieldPolicy: $fieldPolicy,
            stripUnsafeUrisInsteadOfThrowing: false,
            apply152FzPiiPolicy: null,
            piiAnnotatedFields: [],
        );
    }

    /**
     * Partner SDUI sanitization: strips disallowed SDUI component types, dangerous URIs (`javascript:`, `data:`, `vbscript:`),
     * `Hidden` FLS fields (recursively), masks `Masked` fields, and redacts 152-ФЗ PII when `pii_policy !== certified_ru_processor_dpa`.
     *
     * @param array<string, mixed>|string $rawPayload
     * @param list<string> $piiAnnotatedFields
     */
    #[\NoDiscard]
    public function sanitizePartnerPayload(
        array|string $rawPayload,
        ?ResolvedFieldPolicy $fieldPolicy = null,
        string $piiPolicy = 'mask_strict_152fz',
        array $piiAnnotatedFields = [],
        string $trustTier = 'verified_partner',
    ): string {
        return $this->sanitizeInternal(
            rawPayload: $rawPayload,
            fieldPolicy: $fieldPolicy,
            stripUnsafeUrisInsteadOfThrowing: true,
            apply152FzPiiPolicy: $piiPolicy,
            piiAnnotatedFields: $piiAnnotatedFields,
            trustTier: $trustTier,
        );
    }

    /**
     * @param array<string, mixed>|string $rawPayload
     * @param list<string> $piiAnnotatedFields
     */
    private function sanitizeInternal(
        array|string $rawPayload,
        ?ResolvedFieldPolicy $fieldPolicy,
        bool $stripUnsafeUrisInsteadOfThrowing,
        ?string $apply152FzPiiPolicy,
        array $piiAnnotatedFields,
        string $trustTier = 'verified_partner',
    ): string {
        try {
            $canonical = is_string($rawPayload)
                ? $this->canonicalizer->canonicalize($rawPayload, true)
                : $this->canonicalizer->canonicalizeValue($rawPayload, true);
            /** @var mixed $decoded */
            $decoded = json_decode($canonical, true, 64, JSON_THROW_ON_ERROR);
        } catch (DuplicateJsonKeyException|JsonException $e) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'vertical_host.invalid_sdui_payload',
                detail: 'SDUI payload failed strict RFC 8785 JSON validation: '.$e->getMessage(),
                previous: $e,
            );
        }

        if (! is_array($decoded)) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'vertical_host.invalid_sdui_payload',
                detail: 'SDUI payload root must be a JSON object or list.',
            );
        }

        $scrubbed = $this->scrubNode($decoded, $stripUnsafeUrisInsteadOfThrowing);
        if (! is_array($scrubbed)) {
            $scrubbed = [];
        }

        if ($fieldPolicy !== null) {
            $scrubbed = $this->applyFlsProjection($scrubbed, $fieldPolicy);
        }

        if ($apply152FzPiiPolicy !== null && ! array_is_list($scrubbed)) {
            $projector = new ExternalPayloadFlsProjector($this->fieldPolicyEnforcer);
            /** @var array<string, mixed> $scrubbedMap */
            $scrubbedMap = $scrubbed;
            $scrubbed = $projector->project(
                payload: $scrubbedMap,
                fieldPolicy: null,
                piiPolicy: $apply152FzPiiPolicy,
                piiAnnotatedFields: $piiAnnotatedFields,
                trustTier: $trustTier,
            );
        }

        return $this->canonicalizer->canonicalizeValue($scrubbed, true);
    }

    /**
     * @param array<array-key, mixed> $node
     * @return array<array-key, mixed>
     */
    private function applyFlsProjection(
        array $node,
        ResolvedFieldPolicy $fieldPolicy,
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

                $projectedItem = $this->applyFlsProjection($item, $fieldPolicy, $allowListScalars);
                if ($projectedItem === [] && ! $allowListScalars) {
                    continue;
                }
                $projectedList[] = $projectedItem;
            }

            return $projectedList;
        }

        /** @var array<string, mixed> $assocNode */
        $assocNode = $node;
        $projected = $this->fieldPolicyEnforcer->projectRead($fieldPolicy, $assocNode);

        foreach ($assocNode as $key => $value) {
            $strKey = (string) $key;
            if (! is_array($value)) {
                continue;
            }

            $ruleMode = $fieldPolicy->rules[$strKey]['mode'] ?? null;
            if ($ruleMode === FieldPolicyMode::Masked) {
                continue;
            }
            if ($ruleMode === FieldPolicyMode::Hidden) {
                unset($projected[$strKey]);
                continue;
            }
            if ($fieldPolicy->hasChildren($strKey)) {
                continue;
            }

            $childAllowListScalars = $ruleMode === FieldPolicyMode::ReadOnly
                || $ruleMode === FieldPolicyMode::ReadWrite;
            $projectedChild = $this->applyFlsProjection($value, $fieldPolicy, $childAllowListScalars);
            if ($projectedChild !== [] || $childAllowListScalars) {
                $projected[$strKey] = $projectedChild;
            } else {
                unset($projected[$strKey]);
            }
        }

        return $projected;
    }

    private function scrubNode(mixed $node, bool $stripUnsafeUris): mixed
    {
        if (! is_array($node)) {
            return $node;
        }

        if (array_is_list($node)) {
            $items = [];
            foreach ($node as $index => $item) {
                if (is_string($item) && $this->isDangerousUri($item)) {
                    if ($stripUnsafeUris) {
                        continue;
                    }

                    throw new DomainProblem(
                        category: ProblemCategory::Validation,
                        errorCode: 'vertical_host.unsafe_sdui_uri',
                        detail: sprintf('Unsafe URI scheme in SDUI list item [%d].', $index),
                    );
                }

                if (is_array($item) && $this->isDisallowedSduiComponent($item)) {
                    continue;
                }

                $items[] = $this->scrubNode($item, $stripUnsafeUris);
            }

            return $items;
        }

        if ($this->isDisallowedSduiComponent($node)) {
            return [];
        }

        $out = [];
        foreach ($node as $key => $val) {
            $strKey = (string) $key;
            if (
                in_array($strKey, self::FORBIDDEN_KEYS, true)
                || preg_match('/\Aon[A-Z]/', $strKey) === 1
            ) {
                continue;
            }

            if (is_string($val) && $this->isDangerousUri($val)) {
                if ($stripUnsafeUris) {
                    continue;
                }

                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'vertical_host.unsafe_sdui_uri',
                    detail: sprintf('Unsafe URI scheme in SDUI field "%s".', $strKey),
                );
            }

            if (is_array($val) && $this->isDisallowedSduiComponent($val)) {
                continue;
            }

            $out[$strKey] = $this->scrubNode($val, $stripUnsafeUris);
        }

        return $out;
    }

    private function isDangerousUri(string $value): bool
    {
        $normalized = preg_replace('/[\x00-\x1f]+/', '', $value) ?? $value;

        return preg_match('/\A\s*(?:javascript|vbscript|data):/i', $normalized) === 1;
    }

    /**
     * @param array<array-key, mixed> $node
     */
    private function isDisallowedSduiComponent(array $node): bool
    {
        $component = $node['component'] ?? null;
        if (is_string($component)) {
            $normalized = $this->normalizeComponentName($component);

            return ! in_array($normalized, self::ALLOWED_COMPONENT_TYPES, true);
        }

        $type = $node['type'] ?? null;
        if (is_string($type)) {
            $normalized = $this->normalizeComponentName($type);
            if (in_array($normalized, self::FORBIDDEN_COMPONENT_TYPES, true)) {
                return true;
            }

            $hasUiStructure = isset($node['children']) || isset($node['props']) || isset($node['href']) || isset($node['url']);
            if ($hasUiStructure && ! in_array($normalized, self::ALLOWED_COMPONENT_TYPES, true)) {
                return true;
            }
        }

        return false;
    }

    private function normalizeComponentName(string $name): string
    {
        $snaked = (string) preg_replace(
            ['/([a-z0-9])([A-Z])/', '/([A-Z]+)([A-Z][a-z])/'],
            '$1_$2',
            trim($name),
        );
        $collapsed = (string) preg_replace('/_+/', '_', $snaked);

        return strtolower($collapsed);
    }
}
