<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Contracts;

use DateTimeImmutable;
use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};

final readonly class PollDefinition
{
    /** @param list<string> $options */
    public function __construct(
        public string $id,
        public string $question,
        public array $options,
        public bool $anonymous,
        public bool $multiple,
        public bool $changeable,
        public int $minimum,
        public DateTimeImmutable $closesAt,
    ) {
        if ($minimum < 5 || $minimum > 32767) {
            throw new DomainProblem(ProblemCategory::Validation, 'feed.invalid_poll_anonymity_minimum', 'Poll anonymity minimum must be between 5 and 32767.');
        }
        if (!FeedUuid::isValid($id) || trim($question) === '' || strlen($question) > 1024
            || !array_is_list($options) || count($options) < 2 || count($options) > 50
            || $closesAt <= new DateTimeImmutable()) {
            throw new DomainProblem(ProblemCategory::Validation, 'feed.invalid_poll', 'Invalid poll definition.');
        }
        $labels = [];
        foreach ($options as $option) {
            if (!is_string($option) || trim($option) === '' || strlen($option) > 512) {
                throw new DomainProblem(ProblemCategory::Validation, 'feed.invalid_poll_option', 'Invalid poll option.');
            }
            $labels[] = trim($option);
        }
        if (count($labels) !== count(array_unique($labels))) {
            throw new DomainProblem(ProblemCategory::Validation, 'feed.duplicate_poll_option', 'Duplicate poll option.');
        }
    }

    public function enforceLimit(?string $limit): void
    {
        if ($limit === null) {
            return;
        }
        if (!preg_match('/\A[0-9]+\z/', $limit)) {
            throw new DomainProblem(ProblemCategory::Validation, 'feed.invalid_poll_quota_limit', 'Invalid poll quota limit.');
        }
        $normalized = ltrim($limit, '0');
        $normalized = $normalized === '' ? '0' : $normalized;
        if (strlen($normalized) <= 2 && (int) $normalized < count($this->options)) {
            throw new DomainProblem(ProblemCategory::EntitlementRequired, 'feed.poll_options_quota_exceeded', 'Poll options exceed tariff quota.');
        }
    }
}
