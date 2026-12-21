<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Application\Queries;

use FlexCrm\Modules\Sales\Application\Consent\Services\MarketingConsentService;
use FlexCrm\Modules\Sales\Domain\Problems\SalesProblems;
use Illuminate\Support\Str;

final readonly class ReadConsentHistoryQuery
{
    public function __construct(private MarketingConsentService $consents) {}

    /**
     * @return array{items: list<array<string, mixed>>, nextCursor: ?string}
     */
    public function execute(
        string $recipientId,
        string $listId,
        ?string $channel = null,
        ?string $purpose = null,
        ?string $cursor = null,
        int $limit = 50,
    ): array {
        if (!Str::isUuid($recipientId) || !Str::isUuid($listId)) {
            throw SalesProblems::invalidInput('Valid recipientId and listId UUIDs are required.');
        }

        return $this->consents->readEvidenceHistory(
            recipientId: strtolower($recipientId),
            listId: strtolower($listId),
            channel: $channel,
            purpose: $purpose,
            cursor: $cursor,
            limit: $limit,
        );
    }
}
