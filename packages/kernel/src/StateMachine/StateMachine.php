<?php

declare(strict_types=1);

namespace FlexChassis\Kernel\StateMachine;

use BackedEnum;
use Closure;
use FlexChassis\Kernel\Database\StateMachineSqlGuard;
use Illuminate\Database\ConnectionInterface;
use InvalidArgumentException;
use ReflectionMethod;

/**
 * Enforces single-write-path state transitions validated against TransitionGraph
 * and scoped inside StateMachineSqlGuard for explicit target tables.
 */
final readonly class StateMachine
{
    /** @var non-empty-list<string> */
    private array $allowedTables;

    private ?Closure $stateReader;

    /**
     * @param  non-empty-list<string>  $allowedTables
     * @param  (callable(object): string)|null  $stateReader
     */
    public function __construct(
        private TransitionGraph $graph,
        private StateMachineSqlGuard $sqlGuard,
        array $allowedTables,
        private ?ConnectionInterface $connection = null,
        ?callable $stateReader = null,
        private string $gucName = StateMachineSqlGuard::DEFAULT_GUC_NAME,
    ) {
        $this->allowedTables = StateMachineSqlGuard::normalizeAllowedTables($allowedTables);
        $this->stateReader = $stateReader !== null ? $stateReader(...) : null;
    }

    public function onConnection(ConnectionInterface $connection): self
    {
        return new self(
            $this->graph,
            $this->sqlGuard,
            $this->allowedTables,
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
            $this->allowedTables,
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
            if (! method_exists($entity, $method)) {
                continue;
            }
            $ref = new ReflectionMethod($entity, $method);
            if (! $ref->isPublic() || $ref->isStatic() || $ref->getNumberOfRequiredParameters() > 0) {
                continue;
            }
            $value = $entity->{$method}();
            if (($resolved = self::normalizeStateValue($value)) !== null) {
                return $resolved;
            }
        }

        // 1) Declared / dynamic public properties
        $publicProps = get_object_vars($entity);
        foreach (['status', 'state'] as $property) {
            if (array_key_exists($property, $publicProps) && ($resolved = self::normalizeStateValue($publicProps[$property])) !== null) {
                return $resolved;
            }
        }

        // 2) Magic-accessible properties (e.g. ORM models using __isset/__get)
        foreach (['status', 'state'] as $property) {
            if (isset($entity->{$property}) && ($resolved = self::normalizeStateValue($entity->{$property})) !== null) {
                return $resolved;
            }
        }

        throw new InvalidArgumentException(sprintf(
            'Unable to determine current state for entity %s; provide a stateReader or expose status/state.',
            $entity::class,
        ));
    }

    private static function normalizeStateValue(mixed $value): ?string
    {
        if ($value instanceof BackedEnum) {
            $raw = (string) $value->value;

            return $raw !== '' ? $raw : null;
        }

        return is_string($value) && $value !== '' ? $value : null;
    }
}
