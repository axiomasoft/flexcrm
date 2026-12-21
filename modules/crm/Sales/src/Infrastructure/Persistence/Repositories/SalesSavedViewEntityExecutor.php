<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Infrastructure\Persistence\Repositories;

use Closure;
use FlexCrm\Modules\Access\Contracts\PreparedAuthorization;
use FlexCrm\Modules\SavedViews\Domain\Contracts\CompiledFilterQuery;
use FlexCrm\Modules\SavedViews\Domain\Contracts\CursorPage;
use FlexCrm\Modules\SavedViews\Domain\Contracts\EntityFieldDefinition;
use FlexCrm\Modules\SavedViews\Domain\Contracts\SavedViewEntityExecutor;
use FlexCrm\Modules\SavedViews\Infrastructure\Persistence\InMemoryEntityFieldCatalog;
use FlexCrm\Sdk\Entity\EntityTypeKey;
use FlexCrm\Sdk\Operations\OperationContext;
use Illuminate\Database\ConnectionInterface;
use InvalidArgumentException;

/**
 * Sales adapter executing SavedViews queries for `sales.request`, `sales.lead`, `sales.deal`,
 * `sales.contact`, and `sales.company` against tenant-scoped PostgreSQL relations.
 */
final readonly class SalesSavedViewEntityExecutor implements SavedViewEntityExecutor
{
    /** @var list<string> */
    public const array SUPPORTED_ENTITIES = [
        'sales.request',
        'sales.lead',
        'sales.deal',
        'sales.contact',
        'sales.company',
    ];

    /**
     * @param ConnectionInterface|(Closure(): ConnectionInterface) $db
     */
    public function __construct(
        private ConnectionInterface|Closure $db,
    ) {}

    public static function registerCatalog(InMemoryEntityFieldCatalog $catalog): void
    {
        $catalog->registerEntity(EntityTypeKey::fromString('sales.request'), 'crm.crm_requests', [
            new EntityFieldDefinition('subject', 'subject', 'text'),
            new EntityFieldDefinition('status', 'status', 'text'),
            new EntityFieldDefinition('intake_channel', 'intake_channel', 'text'),
            new EntityFieldDefinition('requester_name', 'requester_name', 'text'),
            new EntityFieldDefinition('requester_company_name', 'requester_company_name', 'text'),
            new EntityFieldDefinition('estimated_amount_minor', 'estimated_amount_minor', 'bigint'),
            new EntityFieldDefinition('currency', 'currency', 'text'),
            new EntityFieldDefinition('pipeline_id', 'pipeline_id', 'uuid'),
            new EntityFieldDefinition('stage_id', 'stage_id', 'uuid'),
            new EntityFieldDefinition('owner_id', 'owner_id', 'uuid'),
            new EntityFieldDefinition('owner_department_id', 'owner_department_id', 'uuid'),
            new EntityFieldDefinition('conversation_id', 'conversation_id', 'uuid'),
            new EntityFieldDefinition('converted_lead_id', 'converted_lead_id', 'uuid'),
            new EntityFieldDefinition('converted_deal_id', 'converted_deal_id', 'uuid'),
            new EntityFieldDefinition('created_at', 'created_at', 'timestamptz'),
            new EntityFieldDefinition('updated_at', 'updated_at', 'timestamptz'),
        ]);

        $catalog->registerEntity(EntityTypeKey::fromString('sales.lead'), 'crm.crm_leads', [
            new EntityFieldDefinition('title', 'title', 'text'),
            new EntityFieldDefinition('status', 'status', 'text'),
            new EntityFieldDefinition('estimated_amount_minor', 'estimated_amount_minor', 'bigint'),
            new EntityFieldDefinition('currency', 'currency', 'text'),
            new EntityFieldDefinition('pipeline_id', 'pipeline_id', 'uuid'),
            new EntityFieldDefinition('stage_id', 'stage_id', 'uuid'),
            new EntityFieldDefinition('owner_id', 'owner_id', 'uuid'),
            new EntityFieldDefinition('owner_department_id', 'owner_department_id', 'uuid'),
            new EntityFieldDefinition('contact_id', 'contact_id', 'uuid'),
            new EntityFieldDefinition('crm_company_id', 'crm_company_id', 'uuid'),
            new EntityFieldDefinition('source_request_id', 'source_request_id', 'uuid'),
            new EntityFieldDefinition('converted_deal_id', 'converted_deal_id', 'uuid'),
            new EntityFieldDefinition('created_at', 'created_at', 'timestamptz'),
            new EntityFieldDefinition('updated_at', 'updated_at', 'timestamptz'),
        ]);

        $catalog->registerEntity(EntityTypeKey::fromString('sales.deal'), 'crm.crm_deals', [
            new EntityFieldDefinition('title', 'title', 'text'),
            new EntityFieldDefinition('status', 'status', 'text'),
            new EntityFieldDefinition('amount_minor', 'amount_minor', 'bigint'),
            new EntityFieldDefinition('amount_base_minor', 'amount_base_minor', 'bigint'),
            new EntityFieldDefinition('currency', 'currency', 'text'),
            new EntityFieldDefinition('pipeline_id', 'pipeline_id', 'uuid'),
            new EntityFieldDefinition('stage_id', 'stage_id', 'uuid'),
            new EntityFieldDefinition('owner_id', 'owner_id', 'uuid'),
            new EntityFieldDefinition('owner_department_id', 'owner_department_id', 'uuid'),
            new EntityFieldDefinition('crm_company_id', 'crm_company_id', 'uuid'),
            new EntityFieldDefinition('source_request_id', 'source_request_id', 'uuid'),
            new EntityFieldDefinition('source_lead_id', 'source_lead_id', 'uuid'),
            new EntityFieldDefinition('forecast_category', 'forecast_category', 'text'),
            new EntityFieldDefinition('expected_close_date', 'expected_close_date', 'date'),
            new EntityFieldDefinition('closed_at', 'closed_at', 'timestamptz'),
            new EntityFieldDefinition('created_at', 'created_at', 'timestamptz'),
            new EntityFieldDefinition('updated_at', 'updated_at', 'timestamptz'),
        ]);

        $catalog->registerEntity(EntityTypeKey::fromString('sales.contact'), 'crm.crm_contacts', [
            new EntityFieldDefinition('full_name', 'full_name', 'text'),
            new EntityFieldDefinition('primary_phone', 'primary_phone', 'text'),
            new EntityFieldDefinition('primary_email', 'primary_email', 'text'),
            new EntityFieldDefinition('owner_id', 'owner_id', 'uuid'),
            new EntityFieldDefinition('owner_department_id', 'owner_department_id', 'uuid'),
            new EntityFieldDefinition('source_id', 'source_id', 'uuid'),
            new EntityFieldDefinition('created_at', 'created_at', 'timestamptz'),
            new EntityFieldDefinition('updated_at', 'updated_at', 'timestamptz'),
        ]);

        $catalog->registerEntity(EntityTypeKey::fromString('sales.company'), 'crm.crm_companies', [
            new EntityFieldDefinition('name', 'name', 'text'),
            new EntityFieldDefinition('entity_kind', 'entity_kind', 'text'),
            new EntityFieldDefinition('inn', 'inn', 'text'),
            new EntityFieldDefinition('kpp', 'kpp', 'text'),
            new EntityFieldDefinition('ogrn', 'ogrn', 'text'),
            new EntityFieldDefinition('primary_phone', 'primary_phone', 'text'),
            new EntityFieldDefinition('primary_email', 'primary_email', 'text'),
            new EntityFieldDefinition('domain_root', 'domain_root', 'text'),
            new EntityFieldDefinition('owner_id', 'owner_id', 'uuid'),
            new EntityFieldDefinition('owner_department_id', 'owner_department_id', 'uuid'),
            new EntityFieldDefinition('created_at', 'created_at', 'timestamptz'),
            new EntityFieldDefinition('updated_at', 'updated_at', 'timestamptz'),
        ]);
    }

    public function supports(EntityTypeKey $entityType): bool
    {
        return in_array($entityType->value, self::SUPPORTED_ENTITIES, true);
    }

    public function execute(
        EntityTypeKey $entityType,
        CompiledFilterQuery $compiledQuery,
        CursorPage $page,
        OperationContext $ctx,
    ): array {
        $authorization = $compiledQuery->authorization;
        if (!$authorization instanceof PreparedAuthorization) {
            return ['rows' => [], 'next_cursor' => null];
        }
        $conn = $this->db instanceof Closure ? ($this->db)() : $this->db;
        [$sql, $bindings] = self::appendAuthorizationPredicate($compiledQuery, $entityType, $authorization, $ctx);
        [$pdoSql, $pdoBindings] = self::toPositionalBindings($sql, $bindings);
        $rows = $conn->select($pdoSql, $pdoBindings, false);

        $normalized = [];
        foreach ($rows as $row) {
            $normalized[] = is_object($row) ? get_object_vars($row) : (array) $row;
        }

        $lastRow = $normalized !== [] ? $normalized[count($normalized) - 1] : null;
        $nextCursor = count($normalized) === $page->limit && is_array($lastRow) && isset($lastRow['id'])
            ? (string) $lastRow['id']
            : null;

        return [
            'rows' => $normalized,
            'next_cursor' => $nextCursor,
        ];
    }

    /** @return array{0: string, 1: list<string|int|bool|null>} */
    private static function appendAuthorizationPredicate(
        CompiledFilterQuery $compiled,
        EntityTypeKey $entityType,
        PreparedAuthorization $authorization,
        OperationContext $ctx,
    ): array {
        $bindings = $compiled->bindings;
        $next = static function (string|int|bool|null $value) use (&$bindings): string {
            $bindings[] = $value;

            return '$'.count($bindings);
        };

        $companies = array_values(array_intersect($authorization->companyScopeIds, $ctx->visibleCompanyIds));
        if ($ctx->activeCompanyId !== null) {
            $companies = array_values(array_intersect($companies, [$ctx->activeCompanyId->value]));
        }
        $predicate = self::companyPredicate($companies, $next);
        $scope = $authorization->dataScope;
        if ($scope === 'none') {
            $predicate = 'FALSE';
        } elseif ($scope === 'own') {
            $predicate = '('.$predicate.' AND r."owner_id" = '.$next($authorization->actorId).'::uuid)';
        } elseif (in_array($scope, ['department', 'department_tree'], true)) {
            $ids = $authorization->departmentPlan['ids'] ?? [];
            if (!is_array($ids) || $ids === []) {
                $predicate = 'FALSE';
            } else {
                $predicate = '('.$predicate.' AND r."owner_department_id" = ANY('
                    .$next('{'.implode(',', array_map('strval', $ids)).'}').'::uuid[]))';
            }
        } elseif ($scope === 'coassignee') {
            $predicate = '('.$predicate.' AND r."owner_id" = '.$next($authorization->actorId).'::uuid)';
        } elseif ($scope === 'assigned_object') {
            $predicate = 'FALSE';
        }

        $condition = $authorization->condition;
        $knownConditions = ['dept_membership_filter', 'tree_from_all_memberships', 'task_assignee_only', 'task_accept_author_only'];
        if (array_diff(array_keys($condition), $knownConditions) !== []) {
            $predicate = 'FALSE';
        }
        if (($condition['task_assignee_only'] ?? false) === true || ($condition['task_accept_author_only'] ?? false) === true) {
            $predicate = '('.$predicate.' AND r."owner_id" = '.$next($authorization->actorId).'::uuid)';
        }

        $stage = $authorization->stageScope === []
            ? 'TRUE'
            : (in_array($entityType->value, ['sales.request', 'sales.lead', 'sales.deal'], true)
                ? self::stagePredicate($authorization->stageScope, $next)
                : 'FALSE');
        if ($stage !== 'TRUE') {
            $predicate = '('.$predicate.' AND '.$stage.')';
        }

        $sql = preg_replace('/\s+ORDER BY\s+/i', ' AND '.$predicate.' ORDER BY ', $compiled->sql, 1);
        if (!is_string($sql)) {
            throw new InvalidArgumentException('Unable to append the authorization predicate.');
        }

        return [$sql, $bindings];
    }

    private static function companyPredicate(array $companies, Closure $next): string
    {
        if ($companies === []) {
            return 'FALSE';
        }
        if (count($companies) === 1) {
            return 'r."company_id" = '.$next($companies[0]).'::uuid';
        }

        return 'r."company_id" = ANY('.$next('{'.implode(',', $companies).'}').'::uuid[])';
    }

    private static function stagePredicate(array $scope, Closure $next): string
    {
        if ($scope === []) {
            return 'TRUE';
        }
        $parts = [];
        foreach (($scope['pipelines'] ?? []) as $pipeline => $rule) {
            $stages = is_array($rule) && is_array($rule['visible_stages'] ?? null) ? $rule['visible_stages'] : [];
            if ($stages !== []) {
                $parts[] = '(r."pipeline_id"::text = '.$next((string) $pipeline)
                    .' AND r."stage_id"::text = ANY('.$next('{'.implode(',', array_map('strval', $stages)).'}').'::text[]))';
            }
        }
        $defaults = $scope['default']['visible_stages'] ?? [];
        if (is_array($defaults) && $defaults !== []) {
            $pipelineKeys = array_keys($scope['pipelines'] ?? []);
            $default = 'r."stage_id"::text = ANY('.$next('{'.implode(',', array_map('strval', $defaults)).'}').'::text[])';
            if ($pipelineKeys !== []) {
                $default = '(r."pipeline_id"::text NOT IN ('
                    .implode(',', array_map(static fn (mixed $pipeline): string => $next((string) $pipeline), $pipelineKeys))
                    .') AND '.$default.')';
            }
            $parts[] = $default;
        }

        return $parts === [] ? 'FALSE' : '('.implode(' OR ', $parts).')';
    }

    /**
     * Translates PostgreSQL `$1, $2, ...` parameter placeholders outside SQL string literals
     * into PDO-compatible positional `?` placeholders while preserving binding order/occurrences.
     *
     * @param list<string|int|bool|null> $bindings
     * @return array{0: string, 1: list<string|int|bool|null>}
     */
    private static function toPositionalBindings(string $sql, array $bindings): array
    {
        /** @var list<string|int|bool|null> $positional */
        $positional = [];

        $translated = preg_replace_callback(
            "/'(?:[^']|'')*'|\\\$([1-9][0-9]*)/",
            static function (array $matches) use ($bindings, &$positional): string {
                if (!isset($matches[1]) || $matches[1] === '') {
                    return $matches[0];
                }

                $idx = (int) $matches[1] - 1;
                if (!array_key_exists($idx, $bindings)) {
                    throw new InvalidArgumentException(sprintf(
                        'Missing SQL binding for placeholder "$%s".',
                        $matches[1],
                    ));
                }

                $positional[] = $bindings[$idx];

                return '?';
            },
            $sql,
        );

        if (!is_string($translated)) {
            throw new InvalidArgumentException('Failed to translate positional SQL placeholders.');
        }

        return [$translated, $positional];
    }
}
