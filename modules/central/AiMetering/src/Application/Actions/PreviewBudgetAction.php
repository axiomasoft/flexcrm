<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AiMetering\Application\Actions;

use FlexCrm\Modules\AiMetering\Application\Ports\CreditReservations;
use FlexCrm\Modules\AiMetering\Application\Ports\MeteringLedger;
use FlexCrm\Modules\AiMetering\Application\Services\QuoteCredits;
use FlexCrm\Modules\AiMetering\Domain\Problems\AiMeteringProblems;
use FlexCrm\Modules\AiMetering\Domain\MeteringRequest;
use FlexCrm\Modules\AiMetering\Domain\MeteringResult;

final readonly class PreviewBudgetAction
{
    public function __construct(private MeteringLedger $ledger, private CreditReservations $credits, private QuoteCredits $quotes) {}

    public function execute(MeteringRequest $request): MeteringResult
    {
        $route = $this->ledger->route($request->scope);
        $policy = $this->ledger->policy($request->scope);
        if ($policy->open_unknown_count >= $policy->max_unknown_in_flight) {
            throw AiMeteringProblems::unavailable();
        }
        $quote = $this->quotes->build($request->input, $route)['wire'];
        $this->credits->preview($request->scope, $route, $quote['reserved_credits_minor'], $policy->overdraft_enabled === true);

        return new MeteringResult($quote);
    }
}
