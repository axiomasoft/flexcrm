<?php

declare(strict_types=1);

namespace FlexChassis\Outbox\Routing;

use FlexChassis\Kernel\Events\EventEnvelope;
use InvalidArgumentException;

/**
 * Product-neutral declarative outbox consumer routing descriptor and alias registry.
 *
 * Allows modules to subscribe to or address outbox consumers by declared route name
 * without importing concrete consumer classes across module or cell boundaries.
 */
final readonly class OutboxConsumerNames
{
    /** @var list<array{consumer: string, event_types: list<string>, producer_cells: ?list<string>, require_scope_id: bool}> */
    private array $routes;

    /** @var array<string, string> */
    private array $aliases;

    /**
     * @param list<array{consumer: string, event_types: list<string>, producer_cells?: ?list<string>, require_scope_id?: bool}> $routes
     * @param array<string, string> $aliases
     */
    public function __construct(array $routes = [], array $aliases = [])
    {
        $normalizedRoutes = [];
        foreach ($routes as $route) {
            $consumer = $route['consumer'] ?? null;
            $eventTypes = $route['event_types'] ?? null;
            $producerCells = $route['producer_cells'] ?? null;
            $requireScopeId = $route['require_scope_id'] ?? false;

            if (!is_string($consumer) || $consumer === '' || !is_array($eventTypes) || !array_is_list($eventTypes)) {
                throw new InvalidArgumentException('Invalid outbox consumer route definition.');
            }
            if ($producerCells !== null && !array_is_list($producerCells)) {
                throw new InvalidArgumentException('Invalid outbox route producer_cells list.');
            }
            $normalizedRoutes[] = [
                'consumer' => $consumer,
                'event_types' => array_values($eventTypes),
                'producer_cells' => $producerCells === null ? null : array_values($producerCells),
                'require_scope_id' => (bool) $requireScopeId,
            ];
        }

        $normalizedAliases = [];
        foreach ($aliases as $alias => $consumer) {
            if (!is_string($alias) || $alias === '' || !is_string($consumer) || $consumer === '') {
                throw new InvalidArgumentException('Invalid outbox consumer alias.');
            }
            $normalizedAliases[$alias] = $consumer;
        }

        $this->routes = $normalizedRoutes;
        $this->aliases = $normalizedAliases;
    }

    public function resolve(string $alias, ?string $default = null): ?string
    {
        return $this->aliases[$alias] ?? $default;
    }

    public function require(string $alias): string
    {
        return $this->aliases[$alias] ?? throw new InvalidArgumentException(sprintf('Unknown outbox consumer alias "%s".', $alias));
    }

    /**
     * @param list<string> $existing
     * @return list<string>
     */
    public function consumersFor(EventEnvelope $event, array $existing = []): array
    {
        $matched = $existing;
        foreach ($this->routes as $route) {
            if ($route['require_scope_id'] && $event->scopeId === null) {
                continue;
            }
            if ($route['producer_cells'] !== null && !in_array($event->producerCell, $route['producer_cells'], true)) {
                continue;
            }
            if (!in_array($event->eventType, $route['event_types'], true)) {
                continue;
            }
            $matched[] = $route['consumer'];
        }

        return array_values(array_unique($matched));
    }
}
