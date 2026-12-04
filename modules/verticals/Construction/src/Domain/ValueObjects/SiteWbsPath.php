<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction\Domain\ValueObjects;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use Stringable;

/**
 * Validated PostgreSQL ltree path for construction site WBS hierarchy.
 */
final readonly class SiteWbsPath implements Stringable
{
    public const string PATTERN = '/\A[A-Za-z0-9_]{1,64}(?:\.[A-Za-z0-9_]{1,64}){0,15}\z/';

    private function __construct(public string $value) {}

    #[\NoDiscard]
    public static function fromString(string $path): self
    {
        $normalized = trim($path);
        if (preg_match(self::PATTERN, $normalized) !== 1) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'construction.invalid_wbs_path',
                detail: sprintf('WBS path "%s" must be a valid ltree path of 1..16 alphanumeric/underscore segments.', $path),
                context: ['wbs_path' => $path],
            );
        }

        return new self($normalized);
    }

    #[\NoDiscard]
    public function appendSegment(string $segment): self
    {
        return self::fromString($this->value.'.'.trim($segment));
    }

    #[\NoDiscard]
    public function isDescendantOf(self $ancestor): bool
    {
        return $this->value === $ancestor->value
            || str_starts_with($this->value, $ancestor->value.'.');
    }

    public function __toString(): string
    {
        return $this->value;
    }
}
