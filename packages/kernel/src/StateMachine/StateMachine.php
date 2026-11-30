<?php

declare(strict_types=1);

namespace FlexChassis\Kernel\StateMachine;

use Closure;
use FlexChassis\Kernel\Database\StateMachineSqlGuard;
use Illuminate\Database\ConnectionInterface;
use InvalidArgumentException;

/**
 * Enforces single-write-path state transitions validated against TransitionGraph
 * and scoped inside StateMachineSqlGuard.
 */
final readonly class StateMachine
{
    private ?Closure $stateReader;

    /**
     * @param  (callable(object): string)|null  $stateReader
     */
    public function __construct(
        private TransitionGraph $graph,
        private StateMachineSqlGuard $sqlGuard,
        private ?ConnectionInterface $connection = null,
        ?callable $stateReader = null,
        private string $gucName = StateMachineSqlGuard::DEFAULT_GUC_NAME,
    ) {
        $this->stateReader = $stateReader !== null ? $stateReader(...) : null;
    }

    public function onConnection(ConnectionInterface $connection): self
    {
        return new self(
            $this->graph,
            $this->sqlGuard,
            $connection,
            $this->stateReader,
            $this->gucName,
        );
    }

    /**
     * Fires a validated transition on $entity under a transaction-scoped SQL guard token.
     *
     * @template TReturn
     *
     * @param  callable(object, string, string): TReturn  $apply
     * @return TReturn
     *
     * @throws InvalidTransitionException
     */
    public function fire(object $entity, string $targetState, callable $apply): mixed
    {
        if (trim($targetState) === '') {
            throw new InvalidArgumentException('Target state must be a non-empty string.');
        }

        $currentState = $this->extractState($entity);
        if (! $this->graph->canTransition($currentState, $targetState)) {
            throw new InvalidTransitionException(
                $entity::class,
                $currentState,
                $targetState,
                $this->graph->allowedTargets($currentState),
            );
        }

        return $this->sqlGuard->runGuarded(
            $entity::class,
            static fn (string $token): mixed => $apply($entity, $targetState, $token),
            $this->connection,
            $this->gucName,
        );
    }

    private function extractState(object $entity): string
    {
        if ($this->stateReader !== null) {
            $state = ($this->stateReader)($entity);
            if (! is_string($state) || $state === '') {
                throw new InvalidArgumentException('Configured stateReader must return a non-empty state string.');
            }

            return $state;
        }

        foreach (['currentState', 'status', 'state', 'getStatus', 'getState'] as $method) {
            if (is_callable([$entity, $method])) {
                $value = $entity->{$method}();
                if ($value instanceof \BackedEnum) {
                    return (string) $value->value;
                }
                if (is_string($value) && $value !== '') {
                    return $value;
                }
            }
        }

        $publicProps = get_object_vars($entity);
        foreach (['status', 'state'] as $property) {
            if (array_key_exists($property, $publicProps)) {
                $value = $publicProps[$property];
                if ($value instanceof \BackedEnum) {
                    return (string) $value->value;
                }
                if (is_string($value) && $value !== '') {
                    return $value;
                }
            }
        }

        throw new InvalidArgumentException(sprintf(
            'Unable to determine current state for entity %s; provide a stateReader or expose status/state.',
            $entity::class,
        ));
    }
}
