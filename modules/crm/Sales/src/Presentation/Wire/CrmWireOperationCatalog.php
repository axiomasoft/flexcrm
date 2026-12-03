<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Presentation\Wire;

use FlexChassis\Wire\Server\WireCall;
use FlexChassis\Wire\WireError;
use FlexChassis\Wire\WireOperation;
use Illuminate\Contracts\Foundation\Application;
use LogicException;
use Opis\JsonSchema\Validator;

final readonly class CrmWireOperationCatalog
{
    /** @param array<string, array{operation: WireOperation, callers: list<string>, request: string}> $routes */
    private function __construct(private array $routes) {}

    public static function load(Application $app): self
    {
        $path = $app->basePath('../../contracts/crm/wire-operations.json');
        $raw = is_readable($path) ? file_get_contents($path) : false;
        if ($raw === false) {
            throw new LogicException('The published CRM Wire contract is unavailable.');
        }

        $document = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
        $operations = $document['operations'] ?? null;
        if (($document['cell'] ?? null) !== 'crm' || ($document['entry_transaction_level'] ?? null) !== 0
            || !is_array($operations) || count($operations) !== 20) {
            throw new LogicException('Invalid CRM Wire operation catalog.');
        }

        $routes = [];
        foreach ($operations as $name => $record) {
            if (preg_match('/\Acrm\.(crm|tasks|processes|entities)\.([a-z]+(?:_[a-z]+)*)\z/', $name, $parts) !== 1) {
                throw new LogicException('Invalid CRM Wire operation name.');
            }
            $uri = '/internal/v1/'.$parts[1].'/'.str_replace('_', '-', $parts[2]);
            if (($record['path'] ?? null) !== $uri || ($record['method'] ?? null) !== 'POST'
                || !is_bool($record['mutation'] ?? null) || isset($routes[$uri])
                || !is_array($record['callers'] ?? null) || !array_is_list($record['callers']) || $record['callers'] === []
                || array_filter($record['callers'], 'is_string') !== $record['callers']) {
                throw new LogicException('Invalid CRM Wire operation registration.');
            }

            $routes[$uri] = [
                'operation' => new WireOperation($name, 'POST', $uri, $record['mutation']),
                'callers' => $record['callers'],
                'request' => json_encode($record['request'], JSON_THROW_ON_ERROR),
            ];
        }

        return new self($routes);
    }

    public function operation(string $path): ?WireOperation
    {
        return $this->routes[$path]['operation'] ?? null;
    }

    /** @return list<WireOperation> */
    public function operations(): array
    {
        return array_column($this->routes, 'operation');
    }

    public function assertPayload(WireCall $call): void
    {
        $schema = $this->routes[$call->operation->path]['request'];
        if (!(new Validator())->validate($call->payload(), $schema)->isValid()) {
            throw new WireError('validation_failed', 422, 'Invalid CRM Wire input.');
        }
    }

    public function assertIssuer(WireCall $call): void
    {
        $route = $this->routes[$call->operation->path] ?? null;
        if ($route === null || $route['operation'] != $call->operation
            || !in_array($call->context->issuerCell, $route['callers'], true)) {
            throw new WireError('issuer_forbidden', 403, 'The sender cannot use this CRM Wire operation.');
        }
    }
}
