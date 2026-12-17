<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Infrastructure\Chatom;

use Chatom\Forum\Internal\Schema\Steps\V2\AddHighScaleForumIndexes;
use Chatom\Schema\Internal\Data\CompiledSchema;
use Chatom\Schema\Internal\Data\PlannedStep;
use Chatom\Schema\Internal\Services\SchemaStepRunner;
use Chatom\Schema\Internal\Services\SpaceSchemaFactory;
use Chatom\Schema\Internal\Steps\V1\AddNotificationJoinPosition;
use Chatom\Schema\Internal\Steps\V1\CreateMembers;
use Chatom\Schema\Internal\Steps\V2\AddHighScaleCoreIndexes;
use Chatom\Webhooks\Internal\Schema\Steps\V2\AddHighScaleWebhookIndexes;
use Illuminate\Database\DatabaseManager;
use LogicException;

/**
 * Replays Chatom's StepMigration plan into a fresh baseline. The pinned
 * package plans 44 tables across these spaces with webhooks disabled.
 */
final readonly class ChatomSchemaMigration
{
    // Ordered (space, component, step, class) tuples of migration 34 at c44012aca.
    private const string BASELINE_PLAN_SHA256 = 'b2e0d0dcb683e65bbdf026219bc1dc9a2e30befad11613cc61b055537361fd66';

    public function __construct(private DatabaseManager $database, private CompiledSchema $schema) {}

    public function create(): void
    {
        $this->useMigrationSchema();
        $writer = $this->plan();
        $writer->install();

        $runner = app(SchemaStepRunner::class);
        foreach ($this->installationSteps() as $step) {
            $runner->recordInRegistry($step->space, $step->component, $step->step);
        }
    }

    public function drop(): void
    {
        $this->useMigrationSchema();
        $this->plan()->uninstall();
    }

    /** @return list<string> */
    public function statements(): array
    {
        return $this->plan()->statements();
    }

    private function plan(): FreshChatomSchemaWriter
    {
        $connection = $this->database->connection('pgsql');
        if (array_keys($this->schema->spaces) !== ['default', 'entity_discussions', 'omnichannel']) {
            throw new LogicException('Unexpected Chatom space inventory.');
        }

        $writer = new FreshChatomSchemaWriter($connection);
        foreach ($this->installationSteps() as $step) {
            $space = $this->schema->spaces[$step->space];
            if ($space->connection !== 'pgsql') {
                throw new LogicException('Chatom space must use the migration connection.');
            }
            $schema = SpaceSchemaFactory::make(
                $space,
                $step->component,
                $this->schema->components[$step->component]['tables'],
                $this->schema->referenceable($step->component),
                $writer,
                $this->schema->tableOwners(),
                $step->step,
            );
            (new ($step->class))->up($schema);
        }

        return $writer;
    }

    private function useMigrationSchema(): void
    {
        $connection = $this->database->connection('pgsql');
        if (!$connection->getPdo()->inTransaction() || $connection->getDriverName() !== 'pgsql') {
            throw new LogicException('Chatom installation requires the PostgreSQL migration transaction.');
        }
        $version = $connection->selectOne("SELECT pg_catalog.current_setting('server_version_num') AS version");
        if ((int) $version->version < 190000) {
            throw new LogicException('Messenger migrations require PostgreSQL 19.');
        }
        $connection->statement('SET LOCAL search_path = messenger, pg_catalog, pg_temp');
    }

    /** @return list<PlannedStep> */
    private function installationSteps(): array
    {
        $steps = array_values(array_filter($this->schema->plan(), static function (PlannedStep $step): bool {
            $declaration = [$step->component, $step->step, $step->class];
            // These optional indexes arrived after migration 34. Applying them requires a separate product migration.
            if (in_array($declaration, [
                ['core', '2026_12_12_000001_add_high_scale_core_indexes', AddHighScaleCoreIndexes::class],
                ['forum', '2026_12_12_000418_add_high_scale_forum_indexes', AddHighScaleForumIndexes::class],
                ['webhooks', '2026_12_12_000201_add_high_scale_webhook_indexes', AddHighScaleWebhookIndexes::class],
            ], true)) {
                return false;
            }

            return $step->space === 'default' || !in_array($declaration, [
                ['core', '2026_10_01_000003_create_members', CreateMembers::class],
                ['core', '2026_10_24_000020_add_notification_join_position', AddNotificationJoinPosition::class],
            ], true);
        }));
        $manifest = implode("\n", array_map(static fn (PlannedStep $step): string =>
            implode(':', [$step->space, $step->component, $step->step, $step->class]), $steps));
        if (hash('sha256', $manifest) !== self::BASELINE_PLAN_SHA256) {
            throw new LogicException('Chatom migration 34 differs from its approved baseline plan.');
        }

        return $steps;
    }
}
