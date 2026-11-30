<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Application\Snapshot;

use Brick\Math\BigInteger;
use DateTimeImmutable;
use InvalidArgumentException;

final readonly class SnapshotPolicy
{
    /** @var array<string, string|null> */
    public array $limits;

    /**
     * @param array<string, array{state: string, plan_version: string, effective_from?: string, effective_until?: ?string}> $slots
     * @param array<string, bool> $features
     * @param array<string, mixed> $limits
     */
    public function __construct(
        public string $billingState,
        public string $graceState,
        public string $orgMode,
        public ?DateTimeImmutable $graceUntil,
        public array $slots,
        public array $features,
        array $limits,
    ) {
        if (!in_array($billingState, ['active', 'trial', 'grace_over_quota', 'read_only_suspended', 'archived_export_only'], true)
            || !in_array($graceState, ['none', 'grace_over_quota', 'restricted'], true)
            || !in_array($orgMode, ['single', 'holding'], true) || !isset($slots['base:plan'])) {
            throw new InvalidArgumentException('Invalid snapshot policy posture.');
        }
        foreach ($slots as $name => $slot) {
            if (preg_match('/\A(?:base|app|addon):[a-z][a-z0-9_]+\z/', $name) !== 1 || strlen($name) > 64
                || !in_array($slot['state'] ?? null, ['active', 'grace', 'suspended', 'revoked'], true)
                || !is_string($version = $slot['plan_version'] ?? null) || strlen($version) < 2 || strlen($version) > 120
                || preg_match('/\A[a-z][a-z0-9_.-]*(?:@[A-Za-z0-9_.-]+)?\z/', $version) !== 1
                || array_diff_key($slot, array_flip(['state', 'plan_version', 'effective_from', 'effective_until'])) !== []) {
                throw new InvalidArgumentException('Invalid snapshot slot.');
            }
            foreach (['effective_from', 'effective_until'] as $field) {
                if (isset($slot[$field]) && (!is_string($slot[$field]) || str_contains($slot[$field], "\0")
                    || (DateTimeImmutable::createFromFormat(DATE_ATOM, $slot[$field]) ?: null)?->format(DATE_ATOM) !== $slot[$field])) {
                    throw new InvalidArgumentException('Invalid slot effective time.');
                }
            }
            if (array_key_exists('effective_from', $slot) && $slot['effective_from'] === null) {
                throw new InvalidArgumentException('Invalid slot effective time.');
            }
        }
        foreach ($features as $name => $enabled) {
            self::assertKey($name);
            if (!is_bool($enabled)) {
                throw new InvalidArgumentException('Snapshot feature decisions must be booleans.');
            }
        }
        foreach ($limits as $name => $limit) {
            self::assertKey($name);
            if ($limit !== null) {
                if (!is_string($limit) || preg_match('/\A(?:0|[1-9][0-9]{0,37})\z/', $limit) !== 1) {
                    throw new InvalidArgumentException('Snapshot limits require exact unsigned decimal strings.');
                }
                $limits[$name] = (string) BigInteger::of($limit);
            }
        }
        $this->limits = $limits;
    }

    public function fields(): array
    {
        return [
            'account_billing_state' => $this->billingState,
            'grace_state' => $this->graceState,
            'org_mode' => $this->orgMode,
            'grace_until' => $this->graceUntil?->format(DATE_ATOM),
            'slots' => (object) $this->slots,
            'features' => (object) $this->features,
            'limits' => (object) $this->limits,
        ];
    }

    private static function assertKey(mixed $key): void
    {
        if (!is_string($key) || strlen($key) > 120
            || preg_match('/\A[a-z][a-z0-9_]*(?:\.[a-z][a-z0-9_]+)+\z/', $key) !== 1) {
            throw new InvalidArgumentException('Invalid snapshot policy key.');
        }
    }
}
