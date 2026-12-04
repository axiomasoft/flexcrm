<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Application\Queries;

final readonly class ResolveExternalEntityLinksOutput
{
    /**
     * @param list<string> $externalEntityRefs
     * @param list<string> $summaryPayloadsJson Canonical RFC 8785 JCS JSON objects
     */
    public function __construct(
        public array $externalEntityRefs,
        public array $summaryPayloadsJson,
        public int $totalCount,
    ) {}

    /**
     * @return array<string, array<string, mixed>>
     */
    #[\NoDiscard]
    public function decodedSummariesByRef(): array
    {
        $out = [];
        foreach ($this->summaryPayloadsJson as $json) {
            /** @var mixed $decoded */
            $decoded = json_decode($json, true, 32, JSON_THROW_ON_ERROR);
            if (is_array($decoded) && isset($decoded['entity_ref']) && is_string($decoded['entity_ref'])) {
                /** @var array<string, mixed> $decoded */
                $out[$decoded['entity_ref']] = $decoded;
            }
        }

        return $out;
    }
}
