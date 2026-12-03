<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AiMetering\Application\Actions;

use Brick\Math\BigInteger;
use DateTimeImmutable;
use FlexCrm\Modules\AiMetering\Application\Ports\CreditReservations;
use FlexCrm\Modules\AiMetering\Application\Ports\MeteringLedger;
use FlexCrm\Modules\AiMetering\Application\Services\MeteringReservation;
use FlexCrm\Modules\AiMetering\Application\Services\QuoteCredits;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\AiMetering\Domain\Problems\AiMeteringProblems;
use FlexCrm\Modules\AiMetering\Domain\MeteringRequest;
use FlexCrm\Modules\AiMetering\Domain\MeteringResult;
use stdClass;

final readonly class ReserveCreditsAction
{
    public function __construct(private MeteringLedger $ledger, private CreditReservations $credits, private QuoteCredits $quotes) {}

    public function execute(MeteringRequest $request): MeteringResult
    {
        $scope = $request->scope;
        $attempt = $request->attempt();
        $existing = $this->ledger->record($scope, $attempt);
        $draft = $existing === null ? $this->quotes->build($request->input, $this->ledger->route($scope)) : [];
        $intent = $this->ledger->transaction($scope, $attempt, $request->deadline, function () use ($request, $scope, $attempt, $draft): stdClass {
            $record = $this->ledger->record($scope, $attempt) ?? $this->ledger->start($scope, $attempt);

            return $this->ledger->prepare($record, $request, 'reserve', $draft, $draft['wire']['reserved_credits_minor'] ?? '0');
        });
        if ($intent->state !== 'pending') {
            return $this->result($intent, replayed: true);
        }

        $plan = $intent->request;
        $route = $this->ledger->route($scope);
        $request->deadline->statementTimeoutMs();
        $reserve = $this->credits->prepareReserve($scope, $route, $intent->pending_credits_minor, $intent->external_effect_key);

        return $this->ledger->transaction($scope, $attempt, $request->deadline, function () use ($scope, $attempt, $request, $plan, $reserve): MeteringResult {
            $record = $this->ledger->record($scope, $attempt) ?? throw AiMeteringProblems::unavailable();
            $intent = $this->ledger->prepare($record, $request, 'reserve');
            if ($intent->state !== 'pending') {
                return $this->result($intent, replayed: true);
            }
            $policy = $this->ledger->policy($scope);
            if ($policy->open_unknown_count >= $policy->max_unknown_in_flight) {
                throw AiMeteringProblems::unavailable();
            }
            $route = $this->ledger->route($scope);
            $withinMonthlyCap = true;
            if ($route->monthly_credit_cap !== null) {
                $usage = $this->ledger->monthlyUsage($route->id, $record->id, $record->created_at);
                $withinMonthlyCap = !BigInteger::of($usage['committed'])->plus($usage['held'])
                    ->plus($intent->pending_credits_minor)->isGreaterThan($route->monthly_credit_cap);
            }
            try {
                $held = $route->id === $plan['route_id'] && $route->tariffler_pool_id === $plan['pool_id']
                    && $withinMonthlyCap
                    && new DateTimeImmutable($plan['valid_until']) > new DateTimeImmutable()
                    ? $reserve($policy) : null;
            } catch (DomainProblem $error) {
                if ($error->httpStatus() !== 402) {
                    throw $error;
                }
                $held = null;
            }
            if ($held === null) {
                $this->ledger->update($record, 'reserve_denied');
                $this->ledger->finish($intent, [], succeeded: false);

                return new MeteringResult([]);
            }

            $this->ledger->update($record, 'reserved', [
                'tariffler_reservation_id' => $held->id, 'dispatch_fence' => $held->fence,
            ]);
            $record->tariffler_reservation_id = $held->id;
            $result = $plan['wire'] + MeteringReservation::binding($record) + [
                'metering_record_id' => $record->id, 'dispatch_fence' => $held->fence, 'state_version' => $held->state_version,
            ];
            $this->ledger->finish($intent, $result);

            return new MeteringResult($result);
        });
    }

    private function result(stdClass $intent, bool $replayed): MeteringResult
    {
        if ($intent->state === 'failed') {
            return new MeteringResult([], $replayed);
        }

        return new MeteringResult($intent->result ?? throw AiMeteringProblems::unavailable(), $replayed);
    }
}
