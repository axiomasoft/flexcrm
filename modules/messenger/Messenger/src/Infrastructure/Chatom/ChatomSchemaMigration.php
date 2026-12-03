<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Infrastructure\Chatom;

use Chatom\Schema\Internal\Data\CompiledSchema;
use Chatom\Schema\Internal\Services\SchemaStepRunner;
use Chatom\Schema\Internal\Services\SpaceSchemaFactory;
use Illuminate\Database\DatabaseManager;
use LogicException;

/**
 * Replays Chatom's StepMigration plan into a fresh baseline. The pinned
 * package plans 44 tables across these spaces with webhooks disabled.
 */
final readonly class ChatomSchemaMigration
{
    public function __construct(private DatabaseManager $database, private CompiledSchema $schema) {}

    public function create(): void
    {
        $this->useMigrationSchema();
        $writer = $this->plan();
        $writer->install();

        $runner = app(SchemaStepRunner::class);
        foreach ($this->schema->plan() as $step) {
            if ($this->usesStep($step->space, $step->step)) {
                $runner->recordInRegistry($step->space, $step->component, $step->step);
            }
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
        foreach ($this->schema->plan() as $step) {
            if (!$this->usesStep($step->space, $step->step)) {
                continue;
            }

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

    private function usesStep(string $space, string $step): bool
    {
        return $space === 'default' || !in_array($step, [
            '2026_10_01_000003_create_members',
            '2026_10_24_000020_add_notification_join_position',
        ], true);
    }
}
