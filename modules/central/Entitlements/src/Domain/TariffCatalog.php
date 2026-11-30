<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Domain;

use FlexChassis\Kernel\Money\ZeroFloatAssertion;
use InvalidArgumentException;

final readonly class TariffCatalog
{
    private const TIERS = ['solo', 'smb_pro', 'enterprise'];
    private const SLOT_PRIORITIES = ['base' => 100, 'vertical' => 200, 'addon' => 300];

    /** @var array<string, CatalogVersion> */
    public array $versions;

    /** @param array<string, mixed> $data */
    public function __construct(private array $data)
    {
        ZeroFloatAssertion::assertNoFloatsRecursive($data);
        $slots = $data['slots'] ?? null;
        $plans = $data['plans'] ?? null;
        if (($data['schema_version'] ?? null) !== 1 || !is_array($slots) || !is_array($plans)
            || count($plans) !== count(self::TIERS)) {
            throw new InvalidArgumentException('Invalid tariff catalog header.');
        }

        $versions = [];
        $base = null;
        foreach (self::TIERS as $code) {
            $plan = $plans[$code] ?? null;
            if (!is_array($plan) || !array_key_exists('base_plan', $plan) || $plan['base_plan'] !== $base
                || ($plan['slot'] ?? null) !== 'base:plan') {
                throw new InvalidArgumentException('Invalid base plan inheritance.');
            }
            $versions[$code] = self::version($code, 'base:plan', $base, $plan);
            $base = $code;
        }

        foreach ($slots as $slot => $definition) {
            $kind = $definition['kind'] ?? '';
            if (($definition['slot'] ?? null) !== $slot || !isset(self::SLOT_PRIORITIES[$kind])
                || ($definition['priority'] ?? null) !== self::SLOT_PRIORITIES[$kind]) {
                throw new InvalidArgumentException('Invalid tariff slot definition.');
            }
            foreach ($definition['versions'] ?? [] as $code => $plan) {
                if (isset($versions[$code])) {
                    throw new InvalidArgumentException('Duplicate tariff plan code.');
                }
                $versions[$code] = self::version($code, $slot, null, $plan);
            }
        }
        $this->versions = $versions;
    }

    public function featureKey(string $key): string
    {
        return $this->data['aliases'][$key] ?? $key;
    }

    public function slotKey(string $key): string
    {
        return $key === 'plan' ? 'base:plan' : $key;
    }

    /** @return array{key: string, slot: string, operation: string}|null */
    public function addOnFor(string $key): ?array
    {
        return $this->data['addon_terms'][$key] ?? null;
    }

    /** @return array<string, array{module: string, feature: string}> */
    public function verticals(): array
    {
        $verticals = [];
        foreach ($this->data['slots'] as $slot => $definition) {
            if ($definition['kind'] === 'vertical') {
                $verticals[$slot] = ['module' => $definition['owner_module'], 'feature' => $definition['tariff_feature_key']];
            }
        }

        return $verticals;
    }

    public function hasVerticalSlot(string $slot): bool
    {
        return isset($this->verticals()[$slot]);
    }

    /**
     * Resolve all inherited terms across the full transitive base-plan chain.
     *
     * @return array<string, bool|string|null>
     */
    public function inheritedTerms(string $code): array
    {
        $inherited = [];
        $seen = [$code => true];
        $cursor = $this->versions[$code]->baseCode ?? null;
        while ($cursor !== null) {
            if (isset($seen[$cursor]) || !isset($this->versions[$cursor])) {
                throw new InvalidArgumentException("Invalid base plan inheritance chain for {$code}.");
            }
            $seen[$cursor] = true;
            $inherited += $this->versions[$cursor]->terms;
            $cursor = $this->versions[$cursor]->baseCode;
        }

        return $inherited;
    }

    /** @param array<string, mixed> $plan */
    private static function version(string $code, string $slot, ?string $base, array $plan): CatalogVersion
    {
        $title = $plan['title'] ?? null;
        $terms = $plan['terms'] ?? null;
        if (!is_string($title) || $title === '' || !is_array($terms) || $terms === []) {
            throw new InvalidArgumentException('Invalid tariff plan.');
        }
        foreach ($terms as $key => $term) {
            if (!is_string($key) || preg_match('/\A[a-z][a-z0-9_]*(?:\.[a-z][a-z0-9_]*)+\z/', $key) !== 1) {
                throw new InvalidArgumentException('Invalid tariff feature key.');
            }
            if (!is_bool($term) && $term !== null) {
                Limit::decimal($term);
            }
        }

        return new CatalogVersion($code, $title, $slot, $base, $terms);
    }
}
