<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OrgStructure\Infrastructure\Search;

use FlexCrm\Modules\OrgStructure\Contracts\Search\GlobalSearchProviderInterface;
use FlexCrm\Modules\OrgStructure\Infrastructure\Persistence\PgConnectionResolver;
use Illuminate\Database\Query\Builder;
use Packman\Plugins\Contracts\Registry\ExtensionPlugin;
use Packman\Plugins\Data\Plugin\PluginManifest;
use Packman\Plugins\Enums\Contributions\SlotKind;
use Packman\Plugins\Laravel\PluginRegistrar;

final readonly class OrgSearchProvider implements GlobalSearchProviderInterface
{
    private const array TYPES = [
        'company' => ['org.org_companies', 'name'],
        'department' => ['org.org_departments', 'name'],
        'user' => ['org.org_users', 'full_name'],
    ];

    public function __construct(private PgConnectionResolver $connections) {}

    public function types(): array
    {
        return array_keys(self::TYPES);
    }

    public function displayNameField(string $type): string
    {
        return self::TYPES[$type][1];
    }

    public function find(string $type, string $query, ?string $boundaryId, bool $descending, int $limit, string $fullTextColumn): array
    {
        if ($fullTextColumn !== ($type === 'user' ? 'search_vector_pii' : 'search_vector_public')) {
            throw new \LogicException('Invalid full-text column for organization search.');
        }
        [$relation, $field] = self::TYPES[$type];
        $db = $this->connections->connection();
        $matches = $db->table($relation.' as entry')->whereNull('entry.deleted_at');
        if ($type === 'user') {
            $matches->where('entry.status', 'active')->whereExists(static function (Builder $membership): void {
                $membership->from('org.org_company_members as member')
                    ->whereColumn('member.user_id', 'entry.id')->whereNull('member.deleted_at')
                    ->whereRaw("member.company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[])");
            });
        }
        if ($boundaryId !== null) {
            $matches->where('entry.id', $descending ? '<' : '>', $boundaryId);
        }
        $matches->whereRaw(
            "(entry.{$fullTextColumn} @@ pg_catalog.plainto_tsquery('pg_catalog.simple', ?)
                OR entry.search_name_lower OPERATOR(ext.%) pg_catalog.lower(?)
                OR pg_catalog.strpos(entry.search_name_lower, pg_catalog.lower(?)) > 0)",
            [$query, $query, $query],
        );

        return $matches->orderBy('entry.id', $descending ? 'desc' : 'asc')->limit($limit)
            ->get(['entry.id', 'entry.'.$field])
            ->map(static fn (object $row): array => ['id' => $row->id, 'type' => $type, $field => $row->{$field}])
            ->all();
    }

    public static function registerPlugin(\Illuminate\Contracts\Container\Container $app): void
    {
        $plugin = new class implements ExtensionPlugin {
            public function manifest(): PluginManifest
            {
                return new PluginManifest(GlobalSearchProviderInterface::SLOT, '1.0.0');
            }

            public function register(PluginRegistrar $registrar): void
            {
                $registrar->defineSlot(GlobalSearchProviderInterface::class, SlotKind::Contributor)
                    ->contributeSlot(GlobalSearchProviderInterface::class, 'flexcrm.org.search', OrgSearchProvider::class);
            }
        };
        $app->instance($plugin::class, $plugin);
        \Packman\Plugins\Laravel\ExtensionRegistrar::builtInFor($app, $plugin::class);
    }
}
