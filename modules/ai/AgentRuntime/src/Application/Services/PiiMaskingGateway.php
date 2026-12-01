<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Application\Services;

use FlexCrm\Modules\AgentRuntime\Application\Ports\{NameMorphology, OfflinePiiDetector, PiiMap, PiiTextDetector, TenantKeys};
use FlexCrm\Modules\AgentRuntime\Contracts\{PiiNameSource, RunContext, RuntimeFailure};
use FlexCrm\Modules\AgentRuntime\Domain\PiiMatch;
use stdClass;

final readonly class PiiMaskingGateway
{
    public const TOKEN = '~\[\[PII:([A-Z_]{2,16}):([a-z][0-9]{3,6})(?::([a-z]{3,5}))?\]\]~';

    public function __construct(
        private PiiNameSource $names,
        private OfflinePiiDetector $offline,
        private PiiTextDetector $ids,
        private NameMorphology $morphos,
        private TenantPayloadCipher $crypto,
        private TenantKeys $keys,
        private PiiMap $map,
        private int $hmacVersion = 1,
    ) {}

    public function maskStructured(RunContext $run, #[\SensitiveParameter] mixed $payload): mixed
    {
        $variants = [];
        foreach ($this->names->names($run) as $name) {
            foreach ($this->morphos->variants($name) as $case => $value) {
                if ($value !== '') {
                    $variants[mb_strtolower($value)] ??= [$name, $case];
                }
            }
        }

        return $this->walk($payload, fn (string $text): string => $this->maskText($run, $text, $variants), maskNumbers: true);
    }

    public function hasMappings(RunContext $run): bool
    {
        return $this->map->exists($run);
    }

    public function resolve(RunContext $run, string $category, string $slot, ?string $case): ?string
    {
        $placeholder = "[[PII:{$category}:{$slot}]]";
        $payload = $this->map->find($run, $placeholder);
        if ($payload === null) {
            return null;
        }
        $plain = $this->crypto->open($run->initiator, 'pii', $run->sessionId.'|'.$placeholder, $payload);

        return match (true) {
            $case === null => $plain,
            $category === 'PERSON' => $this->morphos->inflect($plain, $case),
            default => null,
        };
    }

    /** @param array<string, array{string, string}> $names */
    private function maskText(RunContext $run, #[\SensitiveParameter] string $text, array $names): string
    {
        if ($text === '') {
            return $text;
        }
        $hits = $this->ids->detect($text);
        $lower = mb_strtolower($text);
        foreach ($names as $variant => [$name, $case]) {
            if (!str_contains($lower, $variant)) {
                continue;
            }
            $quoted = preg_quote($variant, '~');
            preg_match_all('~(?<![\p{L}\p{N}])'.$quoted.'(?![\p{L}\p{N}])~iu', $text, $found, PREG_OFFSET_CAPTURE);
            foreach ($found[0] as [$match, $offset]) {
                $hits[] = new PiiMatch($offset, strlen($match), 'PERSON', $name, $case);
            }
        }
        // Detect on the original UTF-8 byte offsets. Keep validated structured hits ahead of NER on ties.
        array_push($hits, ...$this->offline->detect($text));
        usort($hits, static fn (PiiMatch $a, PiiMatch $b): int => [$a->offset, -$a->length] <=> [$b->offset, -$b->length]);
        $output = '';
        $cursor = 0;
        foreach ($hits as $hit) {
            if ($hit->offset < $cursor) {
                $cursor = max($cursor, $hit->offset + $hit->length);
                continue;
            }
            $output .= substr($text, $cursor, $hit->offset - $cursor).$this->mapMatch($run, $hit);
            $cursor = $hit->offset + $hit->length;
        }

        return $output.substr($text, $cursor);
    }

    private function mapMatch(RunContext $run, PiiMatch $hit): string
    {
        $scope = $run->initiator;
        $sessionKey = hash_hkdf('sha256', $this->keys->key($scope, 'blind', $this->hmacVersion), 32,
            'flexcrm/ai/pii/session/'.$scope->company().'/'.$run->sessionId);
        $normalized = match ($hit->category) {
            'PHONE', 'CARD', 'PASSPORT', 'SNILS', 'INN_FL', 'BANK_ACC_FL' => preg_replace('/\D/', '', $hit->canonical),
            default => mb_strtolower($hit->canonical),
        };
        $blind = hash_hmac('sha256', $hit->category.':'.$hit->canonical, $sessionKey);
        $subject = hash_hmac('sha256', $hit->category.':'.$normalized, $this->keys->key($scope, 'erasure', $this->hmacVersion));
        sodium_memzero($sessionKey);
        for ($attempt = 0; $attempt < 12; $attempt++) {
            $slot = 'p'.random_int(100000, 999999);
            $placeholder = "[[PII:{$hit->category}:{$slot}]]";
            $payload = $this->crypto->seal($scope, 'pii', $run->sessionId.'|'.$placeholder, $hit->canonical);
            $assigned = $this->map->save($run, $hit->category, $slot, $placeholder, $blind, $subject, $payload);
            if ($assigned !== null) {
                return $hit->case === null ? $assigned : substr($assigned, 0, -2).':'.$hit->case.']]';
            }
        }
        throw new RuntimeFailure(503, 'pii_mapping_unavailable');
    }

    /** @param callable(string): string $transform */
    private function walk(#[\SensitiveParameter] mixed $value, callable $transform, bool $maskNumbers): mixed
    {
        if ($value instanceof stdClass || is_array($value)) {
            $mapped = [];
            foreach ($value as $key => $item) {
                $target = is_int($key) ? $key : $transform($key);
                if (array_key_exists($target, $mapped)) {
                    throw new RuntimeFailure(400, 'invalid_masked_structure');
                }
                $mapped[$target] = $this->walk($item, $transform, $maskNumbers);
            }

            return $value instanceof stdClass ? (object) $mapped : $mapped;
        }
        if (is_string($value)) {
            return $transform($value);
        }
        if ($maskNumbers && is_int($value) && strlen((string) $value) >= 10) {
            $masked = $transform((string) $value);

            return $masked === (string) $value ? $value : $masked;
        }
        if ($value === null || is_bool($value) || is_int($value)) {
            return $value;
        }
        throw new RuntimeFailure(400, 'invalid_masked_structure');
    }
}
