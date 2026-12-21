<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Application\Dtos;

final readonly class DispatchCampaignInput
{
    /**
     * @param list<string> $failedAttemptIds
     * @param array<string, string> $variables
     */
    public function __construct(
        public string $campaignId,
        public string $action,
        public int $expectedVersion,
        public ?string $fixtureId = null,
        public ?string $previewDigest = null,
        public array $failedAttemptIds = [],
        public ?string $operationId = null,
        public array $variables = [],
    ) {}
}
