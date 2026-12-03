<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Application\Actions;

use FlexCrm\Modules\Organization\Application\Ports\OrgTransactionPort;
use FlexCrm\Modules\Organization\Application\Ports\SearchExtensionRegistryPort;
use FlexCrm\Modules\Organization\Contracts\Data\OrgActorContext;
use FlexCrm\Modules\Organization\Contracts\HttpProblemException;
use FlexCrm\Modules\Organization\Contracts\Search\GlobalSearchProviderInterface;
use FlexCrm\Modules\Organization\Contracts\Search\SearchReadProjectorPort;
use LogicException;

final readonly class SearchOrgAction
{
    public function __construct(
        private OrgTransactionPort $transactions,
        private SearchExtensionRegistryPort $registry,
        private SearchReadProjectorPort $projector,
    ) {}

    /** @return array<string, GlobalSearchProviderInterface> */
    public function providers(): array
    {
        $providers = [];
        foreach ($this->registry->providers() as $provider) {
            foreach ($provider->types() as $type) {
                if (isset($providers[$type])) {
                    throw new LogicException('Multiple providers own search type '.$type);
                }
                $providers[$type] = $provider;
            }
        }

        return $providers;
    }

    /**
     * @param  array<string, GlobalSearchProviderInterface>  $providers
     * @param  array{string, string, bool}|null  $cursor
     * @return list<array<string, string>>
     */
    public function execute(
        OrgActorContext $actor,
        string $query,
        string $field,
        array $providers,
        ?array $cursor,
        int $limit,
    ): array {
        $nameFields = [];
        foreach ($providers as $type => $provider) {
            $nameFields[$type] = $provider->displayNameField($type);
        }
        if (preg_match('/(?:^|\s)[\p{L}_][\p{L}\p{N}_]*:/u', $query) === 1
            || !$this->projector->allowsQueryField($field, $nameFields)) {
            throw new HttpProblemException('invalid_query_field', 400);
        }

        $descending = $cursor[2] ?? false;
        if ($descending) {
            krsort($providers, SORT_STRING);
        } else {
            ksort($providers, SORT_STRING);
        }

        return $this->transactions->run(function () use ($actor, $query, $providers, $nameFields, $cursor, $descending, $limit): array {
            $this->projector->beginRead($actor);
            $rows = [];
            foreach ($providers as $type => $provider) {
                if ($cursor !== null && ($descending ? $type > $cursor[0] : $type < $cursor[0])) {
                    continue;
                }
                $boundary = $type === ($cursor[0] ?? null) ? $cursor[1] : null;
                $fullTextColumn = $this->projector->fullTextColumn($type);
                do {
                    $candidates = $provider->find($type, $query, $boundary, $descending, $limit + 1, $fullTextColumn);
                    foreach ($candidates as $candidate) {
                        $boundary = $candidate['id'];
                        if (($candidate['type'] ?? null) !== $type) {
                            continue;
                        }
                        $projected = $this->projector->projectRead($actor, $candidate, $nameFields[$type]);
                        if (($projected['id'] ?? null) !== $boundary || !is_string($projected['display_name'] ?? null)) {
                            continue;
                        }
                        $rows[] = ['type' => $type] + $projected + ['snippet' => $this->registry->snippet($projected['display_name'], $query)];
                        if (count($rows) > $limit) {
                            return $rows;
                        }
                    }
                } while (count($candidates) > $limit);
            }

            return $rows;
        });
    }
}
