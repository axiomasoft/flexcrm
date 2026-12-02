<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Domain;

use DateTimeImmutable;
use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexCrm\Modules\Feed\Contracts\FeedUuid;

final readonly class FeedCursor
{
    public function __construct(public string $timestamp, public string $id)
    {
        if (!FeedUuid::isValid($id) || !preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{6}[+-]\d{2}:\d{2}\z/', $timestamp)
            || DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s.uP', $timestamp) === false
            || DateTimeImmutable::getLastErrors() !== false) {
            throw new DomainProblem(ProblemCategory::Validation, 'feed.invalid_cursor', 'Invalid feed cursor.');
        }
    }

    public static function decode(string $cursor): self
    {
        $contents = base64_decode(strtr($cursor, '-_', '+/'), true);
        $parts = $contents === false ? [] : explode('|', $contents);
        if (count($parts) !== 2) {
            throw new DomainProblem(ProblemCategory::Validation, 'feed.invalid_cursor', 'Invalid feed cursor.');
        }

        return new self($parts[0], $parts[1]);
    }

    public static function encode(string $timestamp, string $id): string
    {
        $value = (new DateTimeImmutable($timestamp))->format('Y-m-d\TH:i:s.uP');

        return rtrim(strtr(base64_encode($value.'|'.$id), '+/', '-_'), '=');
    }
}
