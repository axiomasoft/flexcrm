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

    public function find(string $type, string $query, ?string $boundaryId, bool $descending, int $limit): array
    {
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
            "(pg_catalog.to_tsvector('pg_catalog.simple', entry.{$field}) @@ pg_catalog.plainto_tsquery('pg_catalog.simple', ?)
                OR entry.{$field} OPERATOR(ext.%) ?
                OR pg_catalog.strpos(pg_catalog.lower(entry.{$field}), pg_catalog.lower(?)) > 0)",
            [$query, $query, $query],
        );

        return $matches->orderBy('entry.id', $descending ? 'desc' : 'asc')->limit($limit)
            ->get(['entry.id', 'entry.'.$field.' as display_name'])
            ->map(static fn (object $row): array => ['id' => $row->id, 'type' => $type, 'display_name' => $row->display_name])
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
