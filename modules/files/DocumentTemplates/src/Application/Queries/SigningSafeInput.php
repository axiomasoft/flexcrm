<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentTemplates\Application\Queries;

use DateTimeImmutable;
use FlexCrm\Modules\DocumentTemplates\Domain\Problems\DocumentTemplatesProblems;

final readonly class SigningSafeInput
{
    public function __construct(
        public ?string $partyId = null,
        public ?string $state = null,
        public ?string $from = null,
        public ?string $until = null,
        public ?string $cursor = null,
        public int $limit = 25,
    ) {
        if (($partyId !== null && preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i', $partyId) !== 1)
            || ($state !== null && !in_array($state, ['sealed', 'held'], true))
            || ($from !== null && !ListSigningSafeQuery::isValidTimestamp($from))
            || ($until !== null && !ListSigningSafeQuery::isValidTimestamp($until))
            || ($from !== null && $until !== null && new DateTimeImmutable($from) > new DateTimeImmutable($until))
            || $limit < 1 || $limit > 50) {
            throw DocumentTemplatesProblems::fromCode('invalid_safe_filter', 422);
        }
    }
}
