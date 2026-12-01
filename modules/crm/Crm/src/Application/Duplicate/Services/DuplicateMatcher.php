<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Crm\Application\Duplicate\Services;

use FlexCrm\Modules\AccessControl\Contracts\AccessPipelinePort;
use FlexCrm\Modules\AccessControl\Contracts\FieldPolicyMode;
use FlexCrm\Modules\AccessControl\Contracts\PreparedAuthorization;
use FlexCrm\Modules\Crm\Contracts\DuplicateSearchRepository;
use FlexCrm\Modules\Crm\Contracts\DuplicateVisibility;
use FlexCrm\Modules\Crm\Contracts\RecordType;
use FlexCrm\Modules\Crm\Domain\Contact\ChannelNormalizer;
use FlexCrm\Modules\Crm\Domain\Duplicate\SearchName;
use InvalidArgumentException;

final readonly class DuplicateMatcher
{
    public function __construct(
        private AccessPipelinePort $access,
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
        $normalized = $this->normalizeProbe($probe, $nameField);
        $scope = self::visibilityScope($authorization);

        return $this->access->execute($authorization, function () use ($type, $authorization, $normalized, $scope): array {
            $hits = $this->search->search($type, $authorization->companyId, $normalized);
            if ($hits === []) {
                return [];
            }
            $records = array_map(static fn (array $hit): array => $hit['record'], $hits);
            $visible = $this->visibility->visibleIds($type, $records, $scope);
            $matches = [];
            foreach ($hits as $hit) {
                $id = (string) $hit['record']['id'];
                $isVisible = ($visible[$id] ?? false) === true;
                $match = [
                    'visibility' => $isVisible ? 'visible' : 'restricted',
                    'match_score' => $hit['score'],
                    'matched_signals' => $hit['signals'],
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

    /** @param array<string, string> $probe @return array<string, string> */
    private function normalizeProbe(array $probe, string $nameField): array
    {
        if (isset($probe[$nameField])) {
            $probe['name'] = SearchName::normalize($probe[$nameField]);
        }
        if (isset($probe['primary_phone'])) {
            $probe['primary_phone'] = ChannelNormalizer::normalize('phone', $probe['primary_phone']);
        }
        if (isset($probe['primary_email'])) {
            $probe['primary_email'] = ChannelNormalizer::normalize('email', $probe['primary_email']);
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
            'company_scope_ids' => $authorization->companyScopeIds === [] ? [$authorization->companyId] : $authorization->companyScopeIds,
            'condition' => $authorization->condition,
            'stage_scope' => $authorization->stageScope,
            'mutation' => $authorization->mutation,
            'id_readable' => $idReadable,
        ];
    }
}
