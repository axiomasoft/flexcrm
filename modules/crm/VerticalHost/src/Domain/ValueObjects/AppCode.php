<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Domain\ValueObjects;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;

final readonly class AppCode
{
    public const string PATTERN = '/\A[a-z][a-z0-9_]{1,31}\.[a-z][a-z0-9_]{1,47}\z/';

    public function __construct(public string $value)
    {
        if (preg_match(self::PATTERN, $this->value) !== 1) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'vertical_host.invalid_app_code',
                detail: sprintf('AppCode "%s" must match <vendor>.<app_slug>.', $this->value),
                context: ['app_code' => $this->value],
            );
        }
    }

    #[\NoDiscard]
    public static function fromString(string $value): self
    {
        return new self($value);
    }

    #[\NoDiscard]
    public function vendorNamespace(): string
    {
        return explode('.', $this->value, 2)[0];
    }

    #[\NoDiscard]
    public function appSlug(): string
    {
        return explode('.', $this->value, 2)[1];
    }

    #[\NoDiscard]
    public function equals(self $other): bool
    {
        return $this->value === $other->value;
    }
}
