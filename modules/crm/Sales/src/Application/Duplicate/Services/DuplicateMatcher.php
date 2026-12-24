<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Application\Duplicate\Services;

use FlexCrm\Modules\Access\Contracts\AccessPipeline;
use FlexCrm\Modules\Access\Contracts\FieldPolicyMode;
use FlexCrm\Modules\Access\Contracts\PreparedAuthorization;
use FlexCrm\Modules\Sales\Contracts\DuplicateSearchRepository;
use FlexCrm\Modules\Sales\Contracts\DuplicateVisibility;
use FlexCrm\Modules\Sales\Contracts\RecordType;
use FlexCrm\Modules\Sales\Domain\Contact\ChannelNormalizer;
use FlexCrm\Modules\Sales\Domain\Duplicate\SearchName;
use InvalidArgumentException;

final readonly class DuplicateMatcher
{
    public function __construct(
        private AccessPipeline $access,
        private DuplicateSearchRepository $search,
        private DuplicateVisibility $visibility,
    ) {}

    /** @param array<string, string> $probe @return list<array<string, mixed>> */
    public function match(RecordType $type, array $probe): array
    {
        $nameField = match ($type) {
            RecordType::Company => 'name',
            RecordType::Contact => 'full_name',
            default => throw new InvalidArgumentException('Unsupported duplicate entity.'),
        };
        $allowed = ['primary_phone', 'primary_email', $nameField];
        if ($type === RecordType::Company) {
            array_push($allowed, 'inn', 'kpp', 'ogrn', 'domain_root');
        }
        $probe = array_intersect_key($probe, array_flip($allowed));
        if ($probe === []) {
            return [];
        }
        $authorization = $this->access->prepare(
            $type->permission('view'),
            ['id', ...$allowed],
            query: ['filter' => $probe],
            collection: true,
        );
        if (!in_array($authorization->companyId, $authorization->companyScopeIds, true)) {
            return [];
        }
        $hiddenFields = self::hiddenFields($authorization, $allowed);
        $visibleProbe = array_diff_key($probe, array_flip($hiddenFields));
        if ($visibleProbe === []) {
            return [];
        }
        $normalized = $this->normalizeProbe($visibleProbe, $nameField);
        $scope = self::visibilityScope($authorization);

        return $this->access->execute($authorization, function () use ($type, $authorization, $normalized, $scope, $hiddenFields): array {
            $hits = $this->search->search($type, $authorization->companyId, $normalized);
            if ($hits === []) {
                return [];
            }
            $records = array_map(static fn (array $hit): array => $hit['record'], $hits);
            $visible = $this->visibility->visibleIds($type, $records, $scope);
            $matches = [];
            foreach ($hits as $hit) {
                $signals = self::filterSignals($hit['signals'], $hiddenFields);
                if ($signals === []) {
                    continue;
                }
                $id = (string) $hit['record']['id'];
                $isVisible = $scope['id_readable'] && ($visible[$id] ?? false) === true;
                $match = [
                    'visibility' => $isVisible ? 'visible' : 'restricted',
                    'match_score' => $hit['score'],
                    'matched_signals' => $signals,
                    'owner_department_name' => $hit['owner_department_name'] ?? null,
                ];
                if ($isVisible) {
                    $match['entity_id'] = $id;
                }
                $matches[] = $match;
            }

            return $matches;
        });
    }

    /** @param list<string> $allowed @return list<string> */
    private static function hiddenFields(PreparedAuthorization $authorization, array $allowed): array
    {
        if ($authorization->fields->rules === []) {
            return [];
        }
        $hidden = [];
        foreach ($allowed as $field) {
            if ($authorization->fields->mode($field) === FieldPolicyMode::Hidden) {
                $hidden[] = $field;
            }
        }

        return $hidden;
    }

    /** @param list<string> $signals @param list<string> $hiddenFields @return list<string> */
    private static function filterSignals(array $signals, array $hiddenFields): array
    {
        if ($hiddenFields === []) {
            return $signals;
        }
        $signalToField = [
            'primary_phone' => 'primary_phone', 'exact_phone' => 'primary_phone', 'phone' => 'primary_phone',
            'primary_email' => 'primary_email', 'exact_email' => 'primary_email', 'email' => 'primary_email',
            'inn' => 'inn', 'exact_inn' => 'inn',
            'kpp' => 'kpp', 'ogrn' => 'ogrn', 'domain_root' => 'domain_root',
            'name' => 'name', 'full_name' => 'full_name', 'fuzzy_name' => 'name',
        ];
        $hiddenMap = array_flip($hiddenFields);

        return array_values(array_filter(
            $signals,
            static function (string $signal) use ($signalToField, $hiddenMap): bool {
                $field = $signalToField[$signal] ?? $signal;

                return !isset($hiddenMap[$field]) && !($field === 'name' && isset($hiddenMap['full_name']));
            },
        ));
    }

    /** @param array<string, string> $probe @return array<string, string> */
    private function normalizeProbe(array $probe, string $nameField): array
    {
        if (isset($probe[$nameField])) {
            $probe['name'] = SearchName::normalize($probe[$nameField]);
        }
        if (isset($probe['primary_phone'])) {
            $probe['primary_phone'] = ChannelNormalizer::phone($probe['primary_phone']);
        }
        if (isset($probe['primary_email'])) {
            $probe['primary_email'] = ChannelNormalizer::email($probe['primary_email']);
        }
        if (isset($probe['domain_root'])) {
            $probe['domain_root'] = strtolower(trim($probe['domain_root']));
        }

        return $probe;
    }

    /** @return array<string, mixed> */
    private static function visibilityScope(PreparedAuthorization $authorization): array
    {
        $idReadable = $authorization->fields->rules === []
            || $authorization->fields->mode('id')->rank() >= FieldPolicyMode::ReadOnly->rank();

        return [
            'account_id' => $authorization->accountId,
            'company_id' => $authorization->companyId,
            'actor_id' => $authorization->actorId,
            'data_scope' => $authorization->dataScope,
            'department_plan' => $authorization->departmentPlan,
            'company_scope_ids' => $authorization->companyScopeIds,
            'condition' => $authorization->condition,
            'stage_scope' => $authorization->stageScope,
            'mutation' => $authorization->mutation,
            'id_readable' => $idReadable,
        ];
    }
}
