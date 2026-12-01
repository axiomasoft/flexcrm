<?php

declare(strict_types=1);

namespace FlexChassis\Kernel\Tests\Unit;

use BadMethodCallException;
use FlexChassis\Kernel\Database\StateMachineSqlGuard;
use FlexChassis\Kernel\StateMachine\StateMachine;
use FlexChassis\Kernel\StateMachine\TransitionGraph;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

enum MagicModelDealStatus: string
{
    case Open = 'open';
    case Won = 'won';
}

final class StateMachineMagicCallModelTest extends TestCase
{
    public function test_magic_call_orm_model_with_isset_and_get_transitions_without_invoking_magic_call(): void
    {
        $graph = TransitionGraph::fromArray([
            'open' => ['won'],
            'won' => [],
        ]);
        $guard = new StateMachineSqlGuard;
        $sm = new StateMachine($graph, $guard, ['sales.deals']);

        $stringBackedModel = new class(['status' => 'open'])
        {
            /** @param array<string, mixed> $attributes */
            public function __construct(private array $attributes) {}

            public function __call(string $method, array $parameters): never
            {
                throw new BadMethodCallException(sprintf('Unexpected magic method call "%s()".', $method));
            }

            public function __isset(string $key): bool
            {
                return isset($this->attributes[$key]);
            }

            public function __get(string $key): mixed
            {
                return $this->attributes[$key] ?? null;
            }

            public function setStatus(string $status): void
            {
                $this->attributes['status'] = $status;
            }
        };

        $sm->fire($stringBackedModel, 'won', static function (object $entity, string $next): void {
            $entity->setStatus($next);
        });
        $this->assertSame('won', $stringBackedModel->status);

        $enumBackedModel = new class(['status' => MagicModelDealStatus::Open])
        {
            /** @param array<string, mixed> $attributes */
            public function __construct(private array $attributes) {}

            public function __call(string $method, array $parameters): never
            {
                throw new BadMethodCallException(sprintf('Unexpected magic method call "%s()".', $method));
            }

            public function __isset(string $key): bool
            {
                return isset($this->attributes[$key]);
            }

            public function __get(string $key): mixed
            {
                return $this->attributes[$key] ?? null;
            }

            public function setStatus(MagicModelDealStatus $status): void
            {
                $this->attributes['status'] = $status;
            }
        };

        $sm->fire($enumBackedModel, 'won', static function (object $entity): void {
            $entity->setStatus(MagicModelDealStatus::Won);
        });
        $this->assertSame(MagicModelDealStatus::Won, $enumBackedModel->status);
    }

    public function test_supports_public_current_state_method_and_public_state_property(): void
    {
        $graph = TransitionGraph::fromArray([
            'draft' => ['published'],
            'published' => [],
        ]);
        $guard = new StateMachineSqlGuard;
        $sm = new StateMachine($graph, $guard, ['content.articles']);

        $getterEntity = new class
        {
            private string $internalState = 'draft';

            public function __call(string $method, array $parameters): never
            {
                throw new BadMethodCallException('Should not invoke __call when real method exists.');
            }

            public function currentState(): string
            {
                return $this->internalState;
            }

            public function transitionTo(string $next): void
            {
                $this->internalState = $next;
            }
        };

        $sm->fire($getterEntity, 'published', static function (object $entity, string $next): void {
            $entity->transitionTo($next);
        });
        $this->assertSame('published', $getterEntity->currentState());

        $propEntity = new class
        {
            public string $state = 'draft';
        };

        $sm->fire($propEntity, 'published', static function (object $entity, string $next): void {
            $entity->state = $next;
        });
        $this->assertSame('published', $propEntity->state);
    }

    public function test_entity_without_state_accessors_or_properties_throws_invalid_argument_exception(): void
    {
        $graph = TransitionGraph::fromArray(['open' => ['won']]);
        $guard = new StateMachineSqlGuard;
        $sm = new StateMachine($graph, $guard, ['sales.deals']);

        $opaqueEntity = new class
        {
            public function __call(string $method, array $parameters): never
            {
                throw new BadMethodCallException(sprintf('Unexpected magic call "%s".', $method));
            }
        };

        $this->expectException(InvalidArgumentException::class);
        $sm->fire($opaqueEntity, 'won', static fn (): null => null);
    }
}
