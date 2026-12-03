<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Infrastructure\Access;

use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Sales\Domain\Problems\SalesProblems;
use JsonException;

final class CrmJsonDecoder
{
    /** @return array<string, mixed> */
    public static function decode(string $raw): array
    {
        if (strlen($raw) > 32768 || !str_starts_with(ltrim($raw), '{')) {
            throw SalesProblems::invalidInput();
        }
        try {
            // Validate raw bytes before decoding so duplicate keys cannot override authorized fields.
            $canonical = (new JcsCanonicalizer())->canonicalize($raw, zeroFloat: true);

            return json_decode($canonical, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw SalesProblems::invalidInput();
        }
    }

    /** @param array<string, mixed> $payload */
    public static function digest(array $payload): string
    {
        try {
            $canonical = (new JcsCanonicalizer())->canonicalize(
                json_encode($payload, JSON_THROW_ON_ERROR),
                zeroFloat: true,
            );
        } catch (JsonException) {
            throw SalesProblems::invalidInput();
        }

        return 'jcs-sha256-v1:'.hash('sha256', $canonical);
    }
}
