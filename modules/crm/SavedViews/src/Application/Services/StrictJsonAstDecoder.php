<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SavedViews\Application\Services;

use FlexChassis\Kernel\Json\DuplicateJsonKeyException;
use FlexChassis\Kernel\Json\StreamingJsonLexer;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\FieldViolation;
use FlexChassis\Kernel\Problem\ProblemCategory;
use JsonException;

/**
 * RFC 8785 / S02 strict JSON decoder rejecting duplicate keys before `json_decode()`.
 */
final readonly class StrictJsonAstDecoder
{
    /**
     * @return array<string, mixed>
     */
    #[\NoDiscard]
    public static function decodeObject(string $raw, string $pointer): array
    {
        $decoded = self::decode($raw, $pointer);
        if (! is_array($decoded) || ($decoded !== [] && array_is_list($decoded))) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'views.invalid_filter_ast',
                detail: sprintf('Field "%s" must be a JSON object.', $pointer),
                violations: [new FieldViolation($pointer, 'invalid_json', 'Expected JSON object.')],
            );
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    /**
     * @return list<array<string, mixed>>
     */
    #[\NoDiscard]
    public static function decodeList(string $raw, string $pointer): array
    {
        $decoded = self::decode($raw, $pointer);
        if (! is_array($decoded) || ! array_is_list($decoded)) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'views.invalid_sort_spec',
                detail: sprintf('Field "%s" must be a JSON array.', $pointer),
                violations: [new FieldViolation($pointer, 'invalid_json', 'Expected JSON array.')],
            );
        }

        /** @var list<array<string, mixed>> $decoded */
        return $decoded;
    }

    private static function decode(string $raw, string $pointer): mixed
    {
        if (trim($raw) === '') {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'views.invalid_json',
                detail: sprintf('JSON payload for "%s" must not be empty.', $pointer),
                violations: [new FieldViolation($pointer, 'invalid_json', 'Empty JSON payload.')],
            );
        }

        try {
            if (function_exists('mb_convert_encoding')) {
                StreamingJsonLexer::scan($raw);
            }

            return json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
        } catch (DuplicateJsonKeyException $e) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'views.duplicate_json_key',
                detail: sprintf('Duplicate JSON key rejected in "%s" (RFC 8785 S02).', $pointer),
                violations: [new FieldViolation($pointer, 'duplicate_key', 'Duplicate key in JSON.')],
                previous: $e,
            );
        } catch (JsonException $e) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'views.invalid_json',
                detail: sprintf('Malformed JSON in "%s".', $pointer),
                violations: [new FieldViolation($pointer, 'invalid_json', 'Malformed JSON syntax.')],
                previous: $e,
            );
        }
    }
}
