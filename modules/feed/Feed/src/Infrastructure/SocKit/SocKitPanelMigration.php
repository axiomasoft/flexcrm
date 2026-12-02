<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Infrastructure\SocKit;

use FlexCrm\Modules\Feed\Infrastructure\Repositories\FeedSchema;
use Illuminate\Database\Connection;
use RuntimeException;
use SocKit\Groups\Internal\InitialSchema as GroupsSchema;
use SocKit\Panels\Panel;
use SocKit\Posts\Internal\InitialSchema as PostsSchema;
use SocKit\Reactions\Internal\InitialSchema as ReactionsSchema;
use SocKit\Schema\Internal\PhysicalSchema;
use SocKit\Schema\Internal\SnapshotCatalog;
use SocKit\Schema\Internal\SnapshotDdl;
use SocKit\Schema\Internal\StorageDeployment;
use SocKit\Schema\Internal\StorageLocation;
use SocKit\Schema\Internal\StoragePreflight;
use SocKit\Schema\PanelSchema;
use SocKit\Schema\PanelSchemaCompiler;

final class SocKitPanelMigration
{
    public const array TABLES = [
        'surface_instances', 'receipts', 'outbox', 'tombstones', 'groups', 'group_members',
        'posts', 'post_revisions', 'reactions', 'reaction_counts',
    ];

    public function apply(Connection $db, bool $up): void
    {
        FeedSchema::requirePostgres19($db);
        if ($db->scalar("SELECT pg_catalog.pg_try_advisory_xact_lock(pg_catalog.hashtextextended('social.sck_panel.v1', 0))", [], false) !== true) {
            throw new RuntimeException('Another SocKit schema installation is running.');
        }
        [$schema, $physical] = self::compile($db);
        $program = (new SnapshotDdl())->compile($schema->jsonSerialize(), $physical);
        $expected = array_map(static fn (string $name): string => '"social"."sck_'.$name.'"', self::TABLES);
        if (count($program['tables']) !== count($expected) || array_diff($program['tables'], $expected) !== []) {
            throw new RuntimeException('SocKit panel table inventory changed.');
        }

        $digest = $schema->digest;
        if (!$up) {
            SnapshotCatalog::verify($db->getPdo(), $program['tables'], $digest);
        }
        foreach ($program[$up ? 'up' : 'down'] as $sql) {
            $db->unprepared($sql);
        }
        if ($up) {
            (new SocKitPolicies())->install($db);
            $previous = $db->scalar('SHOW search_path', [], false);
            $db->unprepared('SET LOCAL search_path = pg_catalog');
            foreach ($program['tables'] as $table) {
                $state = $db->selectOne(SnapshotCatalog::SQL, [$table], false);
                $receipt = 'sockit.snapshot.v1:'.$digest.':'.$state->oid.':'.$state->signature;
                $db->unprepared('COMMENT ON TABLE '.$table.' IS '.$db->getPdo()->quote($receipt));
            }
            $db->selectOne("SELECT pg_catalog.set_config('search_path', ?, true)", [$previous], false);
        }
    }

    /** @return array{PanelSchema, PhysicalSchema} */
    public static function compile(Connection $db): array
    {
        $components = [];
        foreach ([new GroupsSchema(), new PostsSchema(), new ReactionsSchema()] as $source) {
            $component = $source->component();
            $components[$component->id] = $component;
        }
        $compiler = new PanelSchemaCompiler();
        $panel = (new FeedPanelProvider())->panel(new Panel(provider: FeedPanelProvider::class));
        $schema = $compiler->compile($panel->materialize($compiler->entities(FeedPanelProvider::MODULES, $components)), $components);
        $deployment = StorageDeployment::fromArray(config('sockit.storage.deployments.pgsql'));
        $physical = (new StoragePreflight())->compile($schema, new StorageLocation($deployment, $db->getDatabaseName(), 'social'), '');
        return [$schema, $physical];
    }

}
