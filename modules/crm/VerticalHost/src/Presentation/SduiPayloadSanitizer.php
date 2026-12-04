<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Presentation;

use FlexChassis\Kernel\Json\DuplicateJsonKeyException;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Access\Contracts\FieldPolicyEnforcer;
use FlexCrm\Modules\Access\Contracts\ResolvedFieldPolicy;
use JsonException;

/**
 * Sanitizes declarative SDUI payloads returned by verticals and external apps:
 * - Rejects duplicate JSON keys and floating-point numbers via RFC 8785 JCS (S02).
 * - Strips executable event handlers and dangerous URI schemes (`javascript:`, `data:`, `vbscript:`).
 * - Enforces field-level security (FLS) projection via `FieldPolicyEnforcer::projectRead()`.
 */
final readonly class SduiPayloadSanitizer
{
    private const array FORBIDDEN_KEYS = [
        'dangerouslySetInnerHTML',
        'rawHtml',
        'innerHTML',
        'script',
    ];

    public function __construct(
        private FieldPolicyEnforcer $fieldPolicyEnforcer,
        private JcsCanonicalizer $canonicalizer = new JcsCanonicalizer(),
    ) {}

    /**
     * @param array<string, mixed>|string $rawPayload
     */
    #[\NoDiscard]
    public function sanitize(array|string $rawPayload, ?ResolvedFieldPolicy $fieldPolicy = null): string
    {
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

        /** @var array<string, mixed> $scrubbed */
        $scrubbed = $this->scrubNode($decoded);

        if ($fieldPolicy !== null) {
            if (isset($scrubbed['data']) && is_array($scrubbed['data']) && ! array_is_list($scrubbed['data'])) {
                /** @var array<string, mixed> $dataMap */
                $dataMap = $scrubbed['data'];
                $scrubbed['data'] = $this->fieldPolicyEnforcer->projectRead($fieldPolicy, $dataMap);
            } elseif (! array_is_list($scrubbed)) {
                $scrubbed = $this->fieldPolicyEnforcer->projectRead($fieldPolicy, $scrubbed);
            }
        }

        return $this->canonicalizer->canonicalizeValue($scrubbed, true);
    }

    private function scrubNode(mixed $node): mixed
    {
        if (! is_array($node)) {
            return $node;
        }

        if (array_is_list($node)) {
            return array_map(fn (mixed $item): mixed => $this->scrubNode($item), $node);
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

            if (is_string($val) && preg_match('/\A\s*(?:javascript|vbscript|data):/i', $val) === 1) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'vertical_host.unsafe_sdui_uri',
                    detail: sprintf('Unsafe URI scheme in SDUI field "%s".', $strKey),
                );
            }

            $out[$strKey] = $this->scrubNode($val);
        }

        return $out;
    }
}
