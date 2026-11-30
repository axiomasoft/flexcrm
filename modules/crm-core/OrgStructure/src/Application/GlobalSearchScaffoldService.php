<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OrgStructure\Application;

use FlexChassis\Wire\WireError;
use FlexCrm\Modules\OrgStructure\Application\Ports\OrgTransactionPort;
use FlexCrm\Modules\OrgStructure\Contracts\Data\OrgActorContext;
use FlexCrm\Modules\OrgStructure\Contracts\Search\GlobalSearchProviderInterface;
use FlexCrm\Modules\OrgStructure\Contracts\Search\SearchReadProjectorPort;
use FlexCrm\Modules\OrgStructure\Infrastructure\Persistence\PgConnectionResolver;
use Packman\Plugins\Contracts\Contributions\Extensions;

final readonly class GlobalSearchScaffoldService
{
    public function __construct(
        private OrgTransactionPort $transactions,
        private Extensions $extensions,
        private SearchReadProjectorPort $projector,
        private PgConnectionResolver $connections,
    ) {}

    /** @return array<string, GlobalSearchProviderInterface> */
    public function providers(): array
    {
        $providers = [];
        foreach ($this->extensions->resolve(GlobalSearchProviderInterface::class) as $provider) {
            foreach ($provider->types() as $type) {
                if (isset($providers[$type])) {
                    throw new \LogicException('Multiple providers own search type '.$type);
                }
                $providers[$type] = $provider;
            }
        }

        return $providers;
    }

    public function search(OrgActorContext $actor, string $query, string $field, array $providers, ?array $cursor, int $limit): array
    {
        if (!$this->projector->allowsQueryField($field) || preg_match('/(?:^|\s)[\p{L}_][\p{L}\p{N}_]*:/u', $query) === 1) {
            throw new WireError('invalid_query_field', 400, 'The requested query field is unavailable.');
        }

        $descending = $cursor[2] ?? false;
        if ($descending) {
            krsort($providers, SORT_STRING);
        } else {
            ksort($providers, SORT_STRING);
        }

        return $this->transactions->run(function () use ($actor, $query, $providers, $cursor, $descending, $limit): array {
            $rows = [];
            foreach ($providers as $type => $provider) {
                if ($cursor !== null && ($descending ? $type > $cursor[0] : $type < $cursor[0])) {
                    continue;
                }
                $boundary = $type === ($cursor[0] ?? null) ? $cursor[1] : null;
                do {
                    $candidates = $provider->find($type, $query, $boundary, $descending, $limit + 1);
                    foreach ($candidates as $candidate) {
                        $boundary = $candidate['id'];
                        $projected = $this->projector->projectRead($actor, $candidate);
                        if (($projected['id'] ?? null) !== $boundary || ($projected['type'] ?? null) !== $type
                            || !is_string($projected['display_name'] ?? null)) {
                            continue;
                        }
                        $rows[] = $projected + ['snippet' => $this->snippet($projected['display_name'], $query)];
                        if (count($rows) > $limit) {
                            return $rows;
                        }
                    }
                } while (count($candidates) > $limit);
            }

            return $rows;
        });
    }

    private function snippet(string $display, string $query): string
    {
        $row = $this->connections->connection()->selectOne(
            "SELECT pg_catalog.ts_headline('pg_catalog.simple', ?,
                pg_catalog.plainto_tsquery('pg_catalog.simple', ?),
                'StartSel=[, StopSel=], MaxWords=12, MinWords=1') AS snippet",
            [$display, $query],
            false,
        );

        return (string) $row->snippet;
    }
}
