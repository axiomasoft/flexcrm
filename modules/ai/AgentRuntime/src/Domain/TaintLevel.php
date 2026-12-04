<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Domain;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;

/**
 * 5-level monotonic Taint Lattice against Indirect Prompt Injection (`ADR-N32`, `03 §4.1`):
 *
 * `TRUSTED_SYSTEM ⊏ TRUSTED_ACTOR ⊏ INTERNAL_STRUCTURED ⊏ UNTRUSTED_INTERNAL_TEXT ⊏ UNTRUSTED_EXTERNAL`
 *
 * The lattice join (`join()`) is strictly monotonic (`max(rank)`): once a run touches
 * untrusted internal or external content, its taint level can never be downgraded.
 */
enum TaintLevel: string
{
    case TrustedSystem = 'TRUSTED_SYSTEM';
    case TrustedActor = 'TRUSTED_ACTOR';
    case InternalStructured = 'INTERNAL_STRUCTURED';
    case UntrustedInternalText = 'UNTRUSTED_INTERNAL_TEXT';
    case UntrustedExternal = 'UNTRUSTED_EXTERNAL';

    public function rank(): int
    {
        return match ($this) {
            self::TrustedSystem => 0,
            self::TrustedActor => 1,
            self::InternalStructured => 2,
            self::UntrustedInternalText => 3,
            self::UntrustedExternal => 4,
        };
    }

    /**
     * Strictly monotonic lattice join (least upper bound): `max($this, $incoming)`.
     */
    #[\NoDiscard]
    public function join(self $incoming): self
    {
        return $incoming->rank() > $this->rank() ? $incoming : $this;
    }

    /**
     * Folds multiple taint levels monotonically from an initial level.
     */
    #[\NoDiscard]
    public static function joinAll(self $initial, self ...$levels): self
    {
        $current = $initial;
        foreach ($levels as $level) {
            $current = $current->join($level);
        }

        return $current;
    }

    /**
     * Returns true iff this taint level belongs to the trusted subset
     * `{TRUSTED_SYSTEM, TRUSTED_ACTOR, INTERNAL_STRUCTURED}`.
     */
    public function isTrusted(): bool
    {
        return $this->rank() <= self::InternalStructured->rank();
    }

    /**
     * Returns true iff this taint level is untrusted
     * (`UNTRUSTED_INTERNAL_TEXT` or `UNTRUSTED_EXTERNAL`).
     */
    public function isUntrusted(): bool
    {
        return ! $this->isTrusted();
    }

    public function isLessThanOrEqual(self $other): bool
    {
        return $this->rank() <= $other->rank();
    }

    public function isGreaterThan(self $other): bool
    {
        return $this->rank() > $other->rank();
    }

    /**
     * Fail-closed parser from canonical taint level string.
     */
    #[\NoDiscard]
    public static function fromCanonical(string $level): self
    {
        $parsed = self::tryFrom($level);
        if ($parsed === null) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'ai.invalid_taint_level',
                detail: sprintf('S11 Violation: unsupported TaintLevel "%s".', $level),
                httpStatusOverride: 422,
            );
        }

        return $parsed;
    }
}
