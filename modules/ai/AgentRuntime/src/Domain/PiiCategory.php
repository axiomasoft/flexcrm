<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Domain;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;

/**
 * Canonical 152-FZ personal data categories stored in `ai.ai_pii_map` (`03 §4.2`).
 *
 * Corporate 10-digit INN (`ИНН-10`) is intentionally excluded: it is public legal-entity
 * registry data (not personal data under 152-FZ) and must never be masked.
 */
enum PiiCategory: string
{
    case Person = 'PERSON';
    case Phone = 'PHONE';
    case Email = 'EMAIL';
    case InnFl = 'INN_FL';
    case Snils = 'SNILS';
    case PassportRf = 'PASSPORT_RF';
    case CardPan = 'CARD_PAN';
    case Address = 'ADDRESS';

    public function shortIdPrefix(): string
    {
        return match ($this) {
            self::Person => 'p',
            self::Phone => 't',
            self::Email => 'e',
            self::InnFl => 'i',
            self::Snils => 's',
            self::PassportRf => 'r',
            self::CardPan => 'c',
            self::Address => 'a',
        };
    }

    public function supportsGrammaticalCase(): bool
    {
        return $this === self::Person;
    }

    /**
     * Fail-closed parser from canonical `ai.ai_pii_map.pii_category` value.
     */
    #[\NoDiscard]
    public static function fromCanonical(string $category): self
    {
        $parsed = self::tryFrom($category);
        if ($parsed === null) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'ai.invalid_pii_category',
                detail: sprintf('Unsupported 152-FZ PII category "%s".', $category),
                httpStatusOverride: 422,
            );
        }

        return $parsed;
    }

    /**
     * @return list<string>
     */
    public static function allValues(): array
    {
        return array_map(
            static fn (self $case): string => $case->value,
            self::cases(),
        );
    }
}
