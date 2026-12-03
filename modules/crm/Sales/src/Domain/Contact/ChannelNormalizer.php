<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Domain\Contact;

use InvalidArgumentException;

final class ChannelNormalizer
{
    public static function phone(string $value): string
    {
        $normalized = str_replace([' ', '(', ')', '-', '.'], '', trim($value));
        if (preg_match('/\A\+[1-9][0-9]{6,14}\z/', $normalized) !== 1) {
            throw new InvalidArgumentException('Phone must include an E.164 country code.');
        }

        return $normalized;
    }

    public static function email(string $value): string
    {
        $normalized = strtolower(trim($value));
        if (strlen($normalized) > 254 || filter_var($normalized, FILTER_VALIDATE_EMAIL) === false) {
            throw new InvalidArgumentException('Invalid email address.');
        }

        return $normalized;
    }
}
