<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Domain\ValueObjects;

/**
 * Irreversible server-side FLS masking engine for `FieldPolicyMode::Masked` (Contour 1 & 4, `ADR-N19`, `S11`).
 *
 * Raw values never leave the server; unknown or malformed inputs always fail closed to `'***'`.
 */
final readonly class FlsMaskingEngine
{
    public const string DEFAULT_REDACTION = '***';

    public const string PATTERN_INN = 'inn';
    public const string PATTERN_PHONE = 'phone';
    public const string PATTERN_PASSPORT = 'passport';
    public const string PATTERN_EMAIL_DOMAIN = 'email_domain';
    public const string PATTERN_MARGIN = 'margin';
    public const string PATTERN_CARD = 'card';
    public const string PATTERN_FULL = 'full';

    /**
     * Masks a value according to `$maskPattern`.
     *
     * Supported patterns:
     * - `inn` / `inn_mask` / `inn_tail` / `77****9012`: `77****9012`
     * - `phone` / `phone_ru` / `phone_last4` / `+7 (***) ***-45-67`: `+7 (***) ***-45-67`
     * - `passport` / `passport_ru` / `**** **5678`: `**** **5678`
     * - `email` / `email_domain`: `***@domain.ru`
     * - `card` / `last4`: `**** 1234`
     * - `margin` / `money` / `amount` / `full` / `redact` / `***` / unknown: `***`
     */
    #[\NoDiscard]
    public static function mask(mixed $value, ?string $maskPattern = null): ?string
    {
        if ($value === null) {
            return null;
        }

        return self::maskNonNull($value, $maskPattern);
    }

    /**
     * Fail-closed masking that always returns a masked non-null string.
     */
    #[\NoDiscard]
    public static function maskNonNull(mixed $value, ?string $maskPattern = null): string
    {
        if ($value === null || is_bool($value) || is_array($value) || is_object($value) || is_resource($value)) {
            return self::DEFAULT_REDACTION;
        }

        $raw = is_string($value) ? trim($value) : (string) $value;
        if ($raw === '') {
            return self::DEFAULT_REDACTION;
        }

        $normalized = strtolower(trim($maskPattern ?? self::PATTERN_FULL));

        return match ($normalized) {
            'inn', 'inn_mask', 'inn_tail', '77****9012', 'xx****xxxx' => self::maskInn($raw),
            'phone', 'phone_ru', 'phone_last4', '+7 (***) ***-45-67', '+7 (***) ***-xx-xx' => self::maskPhone($raw),
            'passport', 'passport_ru', '**** **5678', '**** **xxxx' => self::maskPassport($raw),
            'email', 'email_domain', '***@domain' => self::maskEmail($raw),
            'card', 'last4' => self::maskLast4($raw),
            default => self::DEFAULT_REDACTION,
        };
    }

    private static function maskInn(string $raw): string
    {
        $digits = self::digitsOnly($raw);
        if (strlen($digits) < 7) {
            return self::DEFAULT_REDACTION;
        }

        return substr($digits, 0, 2).'****'.substr($digits, -4);
    }

    private static function maskPhone(string $raw): string
    {
        $digits = self::digitsOnly($raw);
        $len = strlen($digits);
        if ($len < 4) {
            return self::DEFAULT_REDACTION;
        }

        $last4 = substr($digits, -4);
        $tail = substr($last4, 0, 2).'-'.substr($last4, 2, 2);

        $isRussian = str_starts_with($raw, '+7')
            || ($len === 11 && ($digits[0] === '7' || $digits[0] === '8'))
            || $len === 10;

        if ($isRussian) {
            return '+7 (***) ***-'.$tail;
        }

        return '+'.$digits[0].' (***) ***-'.$tail;
    }

    private static function maskPassport(string $raw): string
    {
        $digits = self::digitsOnly($raw);
        if (strlen($digits) < 4) {
            return self::DEFAULT_REDACTION;
        }

        return '**** **'.substr($digits, -4);
    }

    private static function maskEmail(string $raw): string
    {
        if (preg_match('/\A[^@\s]+@([a-z0-9.-]+)\z/i', $raw, $matches) !== 1) {
            return self::DEFAULT_REDACTION;
        }

        return '***@'.strtolower($matches[1]);
    }

    private static function maskLast4(string $raw): string
    {
        $digits = self::digitsOnly($raw);
        if (strlen($digits) < 4) {
            return self::DEFAULT_REDACTION;
        }

        return '**** '.substr($digits, -4);
    }

    private static function digitsOnly(string $raw): string
    {
        $replaced = preg_replace('/[^0-9]/', '', $raw);

        return is_string($replaced) ? $replaced : '';
    }
}
