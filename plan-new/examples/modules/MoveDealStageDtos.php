<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Application\Dtos;

use FlexCrm\Sdk\Attributes\FromRoute;

/**
 * Golden reference InputDTO + OutputDTO for MoveDealStageAction.
 * Compiled into JSON Schema Draft 2020-12 (`additionalProperties: false`, 0 boundary keys, 0 float).
 */
final readonly class MoveDealStageInput
{
    public function __construct(
        #[FromRoute('dealId')]
        public string $dealId,
        public string $targetStageId,
        public int $expectedVersion,
        public ?string $lostReasonCode = null,
        public ?string $comment = null,
    ) {}
}

final readonly class MoveDealStageOutput
{
    public function __construct(
        public string $dealId,
        public string $previousStageId,
        public string $currentStageId,
        public int $newVersion,
        public string $amountMinorUnits,
        public string $currencyCode,
        public string $transitionedAtIso8601,
    ) {}
}
