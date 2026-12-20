<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Infrastructure\Persistence\Repositories;

use Closure;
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
        $conn = $this->db instanceof Closure ? ($this->db)() : $this->db;
        [$pdoSql, $pdoBindings] = self::toPositionalBindings($compiledQuery->sql, $compiledQuery->bindings);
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
