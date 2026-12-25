<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AiMetering\Infrastructure\Repositories;

use Brick\Math\BigInteger;
use Closure;
use DateTimeImmutable;
use FlexCrm\Modules\AiMetering\Application\Ports\CreditReservations;
use FlexCrm\Modules\AiMetering\Application\Ports\TarifflerAuthority;
use FlexCrm\Modules\AiMetering\Domain\Problems\AiMeteringProblems;
use FlexCrm\Modules\AiMetering\Domain\MeteringScope;
use stdClass;
use Tariffler\Core\Access\DecideAccess;
use Tariffler\Core\Data\CommandIdentity;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Enums\CommandResultCode;
use Tariffler\Core\Enums\DecisionOutcome;
use Tariffler\Core\Storage\CommandJournal;
use Tariffler\Quotas\Data\ReservationReceipt;
use Tariffler\Quotas\Enums\PoolMode;
use Tariffler\Quotas\Enums\ReservationState;
use Tariffler\Quotas\Funding\ConfigureFunding;
use Tariffler\Quotas\Funding\GrantLedger;
use Tariffler\Quotas\Storage\QuotaStore;
use Tariffler\Quotas\Storage\UsageStore;
use Tariffler\Quotas\Usage\DispatchReservation;
use Tariffler\Quotas\Usage\ReadUsage;
use Tariffler\Quotas\Usage\ReserveUsage;

final readonly class TarifflerCreditsRepository implements CreditReservations
{
    public function __construct(
        private MeteringDatabase $database,
        private TarifflerMeteringScope $scopes,
        private TarifflerAuthority $authority,
        private ReserveUsage $reserve,
        private DispatchReservation $dispatch,
        private ReadUsage $read,
        private UsageStore $usage,
        private DecideAccess $access,
        private ConfigureFunding $funding,
        private GrantLedger $grants,
        private QuotaStore $quotas,
    ) {}

    public function preview(MeteringScope $scope, stdClass $route, string $credits, bool $overdraft): void
    {
        $query = $this->scopes->query($scope);
        $meter = $this->scopes->meter();
        $db = $this->database->connection();
        $now = CommandJournal::now($db);
        $decision = $this->authority->runRead($scope, DecideAccess::ACTION, fn () => $this->access->decide($query));
        $binding = $this->funding->bindingAt($db, $this->scopes->space(), $decision, $meter, $now)['binding'];
        if ($decision->outcome !== DecisionOutcome::Allow || ($binding->pool_id ?? null) !== $route->tariffler_pool_id
            || $this->quotas->balance($db, $this->scopes->space(), $route->tariffler_pool_id)?->mode !== PoolMode::FiniteGrants->value) {
            throw AiMeteringProblems::exhausted();
        }
        $available = $this->authority->runRead($scope, ReadUsage::REMAINING, fn () => $this->read->remaining($query, $meter));
        if (($available['outcome'] ?? null) !== DecisionOutcome::Allow || !is_string($available['available'] ?? null)) {
            throw AiMeteringProblems::exhausted();
        }
        $included = BigInteger::of($available['available']);
        if (!$this->allows($scope, 'topup_feature')) {
            $included = BigInteger::min($included, $this->grants->eligibleOn($db, $this->scopes->space(), $route->tariffler_pool_id, $now));
        }
        $shortage = BigInteger::of($credits)->minus($included);
        if ($shortage->isPositive() && (!$overdraft || !$this->hasConsent($scope, $meter, $shortage))) {
            throw AiMeteringProblems::exhausted();
        }
    }

    public function prepareReserve(MeteringScope $scope, stdClass $route, string $credits, string $effectKey): Closure
    {
        $meter = $this->scopes->meter();
        $query = $this->scopes->query($scope);
        $identity = CommandIdentity::fromPayload($query->space, $this->scopes->source($scope), ReserveUsage::ACTION,
            $effectKey, ReserveUsage::input($query, $meter, $credits));
        $prepared = $this->authority->runCommand($scope, $identity,
            fn (CommandIdentity $identity) => $this->reserve->prepareReserve($identity, $query, $meter, $credits));
        $topup = $this->allows($scope, 'topup_feature');
        $overdraft = $this->allows($scope, 'overdraft_consent');

        return function (stdClass $policy) use ($scope, $route, $prepared, $topup, $overdraft): ?stdClass {
            $db = $this->database->connection();
            if ($db->transactionLevel() < 1) {
                throw AiMeteringProblems::unavailable();
            }
            // A host policy or route rejection must also undo Tariffler's hold and journal entry.
            return $db->transaction(function () use ($db, $scope, $route, $prepared, $topup, $overdraft, $policy): ?stdClass {
                $receipt = $this->reserve->executePreparedReserve($db, $prepared);
                if (!$this->accepted($receipt) || $receipt->state !== ReservationState::Held || $receipt->reservationId === null) {
                    return null;
                }
                $row = $this->current($receipt->reservationId);
                if ($row->state !== ReservationState::Held->value) {
                    throw AiMeteringProblems::conflict();
                }
                $snapshot = $this->usage->snapshot($db, $row);
                if ($snapshot->pool_id !== $route->tariffler_pool_id
                    || $this->quotas->balance($db, $this->scopes->space(), $snapshot->pool_id)?->mode !== PoolMode::FiniteGrants->value
                    || ($snapshot->billable_max !== '0' && (!$overdraft || $policy->overdraft_enabled !== true
                        || !$this->scopes->allowsConsent($scope, $snapshot->consent->id ?? null)))) {
                    throw AiMeteringProblems::exhausted();
                }
                foreach ($snapshot->parts as $part) {
                    if ($part->pool_id !== null && $part->pool_id !== $snapshot->pool_id
                        && (!$topup || $this->quotas->balance($db, $this->scopes->space(), $part->pool_id)?->mode !== PoolMode::FiniteGrants->value)) {
                        throw AiMeteringProblems::exhausted();
                    }
                }

                return $row;
            });
        };
    }

    public function current(string $id): stdClass
    {
        return $this->usage->reservation($this->database->connection(), $this->scopes->space(), $id)
            ?? throw AiMeteringProblems::unavailable();
    }

    public function dispatchPermitted(MeteringScope $scope, stdClass $hold, stdClass $policy): bool
    {
        $snapshot = $this->usage->snapshot($this->database->connection(), $hold);

        return $snapshot->billable_max === '0'
            || ($policy->overdraft_enabled === true && $this->scopes->allowsConsent($scope, $snapshot->consent->id ?? null));
    }

    public function authorize(MeteringScope $scope, string $id, string $attempt, int $version, int $fence, string $key): bool
    {
        $query = $this->scopes->query($scope);
        $args = [$query, $id, $version, $fence, $attempt];
        $identity = CommandIdentity::fromPayload($query->space, $this->scopes->source($scope), DispatchReservation::AUTHORIZE,
            $key, DispatchReservation::input(...$args));
        $receipt = $this->authority->runCommand($scope, $identity,
            fn (CommandIdentity $identity) => $this->dispatch->authorizeDispatch($identity, ...$args));
        $this->accepted($receipt);

        return $receipt->dispatchAuthorized === true && $receipt->command->replayed === false;
    }

    public function renew(MeteringScope $scope, string $id, int $version, int $fence, DateTimeImmutable $lease, string $key): ?array
    {
        $query = $this->scopes->query($scope);
        $identity = CommandIdentity::fromPayload($query->space, $this->scopes->source($scope), DispatchReservation::RENEW, $key,
            DispatchReservation::input($query, $id, $version, $fence, leaseUntil: $lease));

        $receipt = $this->authority->runCommand($scope, $identity,
            fn (CommandIdentity $identity) => $this->dispatch->renew($identity, $query, $id, $version, $fence, $lease));
        if (!$this->accepted($receipt)) {
            return null;
        }

        return [
            'dispatch_fence' => $receipt->fence ?? throw AiMeteringProblems::unavailable(),
            'state_version' => $receipt->stateVersion ?? throw AiMeteringProblems::unavailable(),
            'lease_until' => ($receipt->leaseUntil ?? throw AiMeteringProblems::unavailable())->format(DATE_RFC3339_EXTENDED),
        ];
    }

    /** @return Closure(): bool */
    public function prepareRelease(MeteringScope $scope, stdClass $row, string $key, ?string $evidence): Closure
    {
        $query = $this->scopes->query($scope);
        $ref = $evidence === null ? null : new Ref('flexcrm', 'provider_no_effect', $evidence);
        $attempt = $ref === null ? null : $row->dispatch_attempt;
        $action = $ref === null ? DispatchReservation::RELEASE : DispatchReservation::NO_EFFECT;
        $args = [$query, $row->id, $row->state_version, $row->fence, $attempt];
        $identity = CommandIdentity::fromPayload($query->space, $this->scopes->source($scope), $action, $key,
            DispatchReservation::input(...$args, noEffect: $ref));
        $prepared = $this->authority->runCommand($scope, $identity,
            fn (CommandIdentity $identity) => $this->dispatch->prepareRelease($identity, ...$args, noEffect: $ref));

        return function () use ($prepared): bool {
            $db = $this->database->connection();
            if ($db->transactionLevel() < 1) {
                throw AiMeteringProblems::unavailable();
            }

            return $this->accepted($this->dispatch->executePreparedDispatch($db, $prepared));
        };
    }

    public function release(MeteringScope $scope, stdClass $row, string $key, ?string $evidence): bool
    {
        $query = $this->scopes->query($scope);
        $ref = $evidence === null ? null : new Ref('flexcrm', 'provider_no_effect', $evidence);
        $attempt = $ref === null ? null : $row->dispatch_attempt;
        $action = $ref === null ? DispatchReservation::RELEASE : DispatchReservation::NO_EFFECT;
        $args = [$query, $row->id, $row->state_version, $row->fence, $attempt];
        $identity = CommandIdentity::fromPayload($query->space, $this->scopes->source($scope), $action, $key,
            DispatchReservation::input(...$args, noEffect: $ref));

        return $this->accepted($this->authority->runCommand($scope, $identity,
            fn (CommandIdentity $identity) => $this->dispatch->release($identity, ...$args, noEffect: $ref)));
    }

    public function expire(stdClass $row): void
    {
        $state = ReservationState::from($row->state);
        if (in_array($state, [ReservationState::Held, ReservationState::Dispatching], true)) {
            $receipt = $this->dispatch->escalateExpiredDispatch($row->space_id, $row->id, $row->state_version, $row->fence, $state);
            $this->accepted($receipt);
        }
    }

    private function allows(MeteringScope $scope, string $feature): bool
    {
        $query = $this->scopes->query($scope, $feature);

        return $this->authority->runRead($scope, DecideAccess::ACTION,
            fn (): bool => $this->access->decide($query)->outcome === DecisionOutcome::Allow);
    }

    private function hasConsent(MeteringScope $scope, string $meter, BigInteger $shortage): bool
    {
        if (!$this->allows($scope, 'overdraft_consent')) {
            return false;
        }
        $monthly = $this->scopes->query($scope);
        $decision = $this->authority->runRead($scope, DecideAccess::ACTION,
            fn () => $this->access->decide($monthly));
        $db = $this->database->connection();
        $consent = $decision->overageFunding === null ? null : $this->funding->consentAt(
            $db, $this->scopes->space(), $decision->overageFunding, $meter, CommandJournal::now($db),
            $decision->policyEpoch, $decision->payerRef,
        );

        return $consent !== null && $consent->mode === 'postpaid' && $this->scopes->allowsConsent($scope, $consent->id)
            && !$shortage->isGreaterThan($consent->cap_minor);
    }

    private function accepted(ReservationReceipt $receipt): bool
    {
        return match ($receipt->command->resultCode) {
            CommandResultCode::Succeeded => true,
            CommandResultCode::Busy => throw AiMeteringProblems::commandInProgress('The AI credit command is in progress.'),
            CommandResultCode::IdempotencyConflict => throw AiMeteringProblems::conflict(),
            default => false,
        };
    }
}
