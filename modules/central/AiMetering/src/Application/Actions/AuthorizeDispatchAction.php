<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AiMetering\Application\Actions;

use DateTimeImmutable;
use FlexCrm\Modules\AiMetering\Application\Ports\CreditReservations;
use FlexCrm\Modules\AiMetering\Application\Ports\MeteringLedger;
use FlexCrm\Modules\AiMetering\Application\Services\MeteringReservation;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\AiMetering\Domain\Problems\AiMeteringProblems;
use FlexCrm\Modules\AiMetering\Domain\MeteringRequest;
use FlexCrm\Modules\AiMetering\Domain\MeteringResult;
use stdClass;

final readonly class AuthorizeDispatchAction
{
    public function __construct(
        private MeteringLedger $ledger,
        private MeteringReservation $reservation,
        private CreditReservations $credits,
    ) {}

    public function execute(MeteringRequest $request): MeteringResult
    {
        $scope = $request->scope;
        $attempt = $request->attempt();
        $id = $request->reservation();
        $intent = $this->ledger->transaction($scope, $attempt, $request->deadline, function () use ($request, $id): stdClass|MeteringResult {
            $record = $this->reservation->require($request);
            if ($this->ledger->intent($record, 'dispatch') !== null) {
                return $this->ledger->prepare($record, $request, 'dispatch');
            }
            $hold = $this->credits->current($id);
            if ($record->state !== 'reserved' || $hold->state !== 'held'
                || !$this->permitted($request, $record, $hold)) {
                return new MeteringResult(MeteringReservation::binding($record) + ['dispatch_authorized' => false, 'replayed' => false]);
            }

            return $this->ledger->prepare($record, $request, 'dispatch', [
                'version' => $hold->state_version, 'fence' => $hold->fence,
            ]);
        });
        if ($intent instanceof MeteringResult) {
            return $intent;
        }
        if ($intent->state !== 'pending') {
            return $this->replay($intent);
        }

        $request->deadline->statementTimeoutMs();
        $fresh = $this->credits->authorize($scope, $id, MeteringReservation::dispatchAttempt($attempt),
            $intent->request['version'], $intent->request['fence'], $intent->external_effect_key);

        return $this->ledger->transaction($scope, $attempt, $request->deadline, function () use ($request, $id, $fresh): MeteringResult {
            $record = $this->reservation->require($request);
            $intent = $this->ledger->prepare($record, $request, 'dispatch');
            if ($intent->state !== 'pending') {
                // A concurrent replay can persist the result before the fresh caller returns from Tariffler.
                $fence = (int) $record->dispatch_fence;
                if ($fresh && $intent->state === 'succeeded' && $record->state === 'dispatching'
                    && ($intent->result['dispatch_fence'] ?? null) === $fence
                    && $this->canDispatch($request, $record, $this->credits->current($id), $fence)) {
                    return new MeteringResult(array_replace($intent->result, ['replayed' => false]));
                }

                return $this->replay($intent);
            }
            $hold = $this->credits->current($id);
            $dispatching = in_array($hold->state, ['dispatching', 'pending_reconciliation'], true)
                && $hold->dispatch_attempt === MeteringReservation::dispatchAttempt($record->attempt_key);
            $result = MeteringReservation::binding($record) + ['dispatch_authorized' => $dispatching, 'replayed' => !$fresh && $dispatching];
            if ($dispatching && $record->state === 'reserved') {
                $fence = $intent->request['fence'] + 1;
                $this->ledger->update($record, 'dispatching', ['dispatch_fence' => $fence]);
                $wire = $this->reservation->plan($record)['wire'];
                $result += [
                    'external_effect_key' => $intent->external_effect_key,
                    'dispatch_fence' => $fence,
                    'limits' => [
                        'max_output_tokens' => $wire['clamped_max_output_tokens'],
                        'max_reasoning_tokens' => $wire['clamped_max_reasoning_tokens'],
                        'max_audio_input_ms' => $wire['max_audio_input_ms'],
                        'max_audio_output_ms' => $wire['max_audio_output_ms'],
                    ],
                ];
                if (!$this->canDispatch($request, $record, $hold, $fence)) {
                    $result['replayed'] = true;
                }
            } elseif ($dispatching) {
                $result['replayed'] = true;
            }
            $this->ledger->finish($intent, $result, $dispatching);

            return new MeteringResult($result, $result['replayed']);
        });
    }

    private function canDispatch(MeteringRequest $request, stdClass $record, stdClass $hold, int $fence): bool
    {
        return $hold->state === 'dispatching' && $hold->fence === $fence
            && $hold->dispatch_attempt === MeteringReservation::dispatchAttempt($record->attempt_key)
            && new DateTimeImmutable($hold->lease_until) > new DateTimeImmutable()
            && $this->permitted($request, $record, $hold);
    }

    private function permitted(MeteringRequest $request, stdClass $record, stdClass $hold): bool
    {
        $policy = $this->ledger->policy($request->scope);
        $plan = $this->reservation->plan($record);
        try {
            $route = $this->ledger->route($request->scope);
        } catch (DomainProblem $failure) {
            if ($failure->httpStatus() === 402) {
                return false;
            }
            throw $failure;
        }

        return $policy->open_unknown_count < $policy->max_unknown_in_flight
            && $route->id === $plan['route_id'] && $route->tariffler_pool_id === $plan['pool_id']
            && new DateTimeImmutable($plan['valid_until']) > new DateTimeImmutable()
            && $this->credits->dispatchPermitted($request->scope, $hold, $policy);
    }

    private function replay(stdClass $intent): MeteringResult
    {
        $data = $intent->result ?? throw AiMeteringProblems::unavailable();
        $data['replayed'] = true;

        return new MeteringResult($data, replayed: true);
    }
}
