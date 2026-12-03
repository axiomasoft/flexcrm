<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Infrastructure\Chatom;

use Chatom\Schema\Internal\Contracts\SchemaWriter;
use Chatom\Schema\Internal\Data\SchemaObject;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;
use LogicException;

final class FreshChatomSchemaWriter implements SchemaWriter
{
    /** @var array<string, Blueprint> */
    private array $tables = [];

    /** @var array<string, list<SchemaObject>> */
    private array $checks = [];

    /** @var list<Closure(Connection): void> */
    private array $backfills = [];

    public function __construct(private readonly Connection $database)
    {
        $database->getSchemaBuilder();
    }

    public function connection(): Connection
    {
        return $this->database;
    }

    public function create(string $table, Closure $define): void
    {
        if (isset($this->tables[$table]) || preg_match('/\Achatom_(?:msg|ent|omni)_[a-z0-9_]+\z/', $table) !== 1) {
            throw new LogicException('Unexpected Chatom installation table.');
        }

        $blueprint = new Blueprint($this->database, $table);
        $blueprint->create();
        $define($blueprint);
        $this->tables[$table] = $blueprint;
    }

    public function alter(string $table, Closure $define): void
    {
        $target = $this->tables[$table] ?? throw new LogicException('Unknown Chatom installation table.');
        $addition = new Blueprint($this->database, $table);
        $addition->create();
        $define($addition);
        if (count($addition->getCommands()) !== 1) {
            throw new LogicException('Chatom baseline upgrades may only add columns.');
        }

        $existing = array_map(static fn ($column): mixed => $column->get('name'), $target->getColumns());
        foreach ($addition->getColumns() as $column) {
            $name = $column->get('name');
            $type = $column->get('type');
            if (!is_string($name) || !is_string($type) || $column->get('change') || in_array($name, $existing, true)) {
                throw new LogicException('Chatom baseline upgrades may only add new columns.');
            }

            $target->addColumn($type, $name, $column->getAttributes());
        }
    }

    public function createObject(SchemaObject $object): void
    {
        if ($object->kind !== SchemaObject::CHECK || !isset($this->tables[$object->table])) {
            throw new LogicException('Unexpected Chatom installation schema object.');
        }
        $this->checks[$object->table][] = $object;
    }

    public function backfill(Closure $work): void
    {
        $this->backfills[] = $work;
    }

    public function drop(string $table): never
    {
        throw new LogicException('Chatom baseline definitions must create a fresh schema.');
    }

    public function dropObject(SchemaObject $object): never
    {
        throw new LogicException('Chatom baseline definitions must create a fresh schema.');
    }

    public function install(): void
    {
        foreach ($this->statements() as $sql) {
            $this->database->statement($sql);
        }

        foreach ($this->backfills as $work) {
            $work($this->database);
        }
    }

    public function uninstall(): void
    {
        foreach (array_reverse(array_keys($this->tables)) as $table) {
            $this->database->getSchemaBuilder()->drop('messenger.'.$table);
        }
    }

    /** @return list<string> */
    public function statements(): array
    {
        $grammar = $this->database->getSchemaGrammar();
        $statements = [];
        foreach ($this->tables as $table => $blueprint) {
            $sql = $blueprint->toSql();
            $create = array_shift($sql);
            if (!is_string($create) || !str_starts_with($create, 'create table ') || !str_ends_with($create, ')')) {
                throw new LogicException("Unexpected CREATE form for {$table}.");
            }

            $constraints = [];
            $indexes = [];
            $constraintPrefix = 'alter table '.$grammar->wrapTable($table).' add ';
            foreach ($sql as $statement) {
                if (str_starts_with($statement, $constraintPrefix)) {
                    $constraints[] = substr($statement, strlen($constraintPrefix));
                } elseif (preg_match('/\Acreate (?:unique )?index /', $statement) === 1) {
                    $indexes[] = $statement;
                } else {
                    throw new LogicException("Unexpected DDL for {$table}.");
                }
            }

            foreach ($this->checks[$table] ?? [] as $check) {
                $constraints[] = 'constraint '.$grammar->wrap($check->name).' check ('.$check->expression.')';
            }

            $statements[] = $constraints === [] ? $create : substr($create, 0, -1).', '.implode(', ', $constraints).')';
            array_push($statements, ...$indexes);
        }

        return $statements;
    }
}
