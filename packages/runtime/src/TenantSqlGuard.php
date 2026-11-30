<?php

declare(strict_types=1);

namespace FlexChassis\Runtime;

use FlexChassis\Kernel\Scope\ScopeContext;
use Illuminate\Database\Connection;
use InvalidArgumentException;
use LogicException;
use PDO;
use WeakMap;

final class TenantSqlGuard
{
    /** @var array<string, array<string, array{schema: string, table: string, column: string}>> */
    private array $tables = [];

    /** @var WeakMap<PDO, array<string, bool>> */
    private WeakMap $metadata;

    /** @var WeakMap<Connection, ScopeContext> */
    private WeakMap $contexts;

    public function __construct()
    {
        $this->metadata = new WeakMap();
        $this->contexts = new WeakMap();
    }

    public function register(string $connection, string $schema, string $table, string $column): void
    {
        foreach ([$schema, $table, $column] as $identifier) {
            if (preg_match('/\A[a-z_][a-z0-9_]{0,62}\z/', $identifier) !== 1) {
                throw new InvalidArgumentException('Invalid scoped SQL identifier.');
            }
        }
        $this->tables[$connection][$schema.'.'.$table] = ['schema' => $schema, 'table' => $table, 'column' => $column];
    }

    /** @param list<string> $tokens
     *  @return list<array{schema: string, table: string, column: string}>
     */
    public function targets(Connection $connection, array $tokens): array
    {
        $targets = [];
        $name = $connection->getName() ?? '';
        foreach ($this->tables[$name] ?? [] as $target) {
            if (in_array($target['table'], $tokens, true) || in_array('"'.$target['table'].'"', $tokens, true)) {
                $targets[] = $target;
            }
        }
        return $targets;
    }

    public function context(Connection $connection): ScopeContext
    {
        if ($connection->transactionLevel() <= 0 || !isset($this->contexts[$connection])) {
            throw new LogicException('Scoped SQL requires an active verified tenant transaction.');
        }
        return $this->contexts[$connection];
    }

    /**
     * @template T
     * @param callable(): T $work
     * @return T
     * @internal Called by the tenant runtime after the kernel admits the tenant transaction.
     */
    public function within(Connection $connection, ScopeContext $context, callable $work): mixed
    {
        if (isset($this->contexts[$connection]) || $connection->transactionLevel() <= 0) {
            throw new LogicException('Invalid scoped SQL frame entry.');
        }
        $this->contexts[$connection] = $context;
        try {
            return $work();
        } finally {
            unset($this->contexts[$connection]);
        }
    }

    /** @param list<array{schema: string, table: string, column: string}> $targets */
    public function assertAllowed(Connection $connection, ScopeContext $context, array $targets): void
    {
        $pdo = $connection->getPdo();
        $cached = $this->metadata[$pdo] ?? [];
        foreach ($targets as ['schema' => $schema, 'table' => $table, 'column' => $column]) {
            if ($context->scopeDescriptor->columnName() !== $column) {
                throw new LogicException('Scope descriptor does not match the registered table.');
            }
            $key = implode("\0", [$connection->getName() ?? '', $schema, $table, $column]);
            if (!array_key_exists($key, $cached)) {
                $probe = $pdo->prepare(<<<'SQL'
                    SELECT a.attnotnull AS required
                      FROM pg_catalog.pg_class t
                      JOIN pg_catalog.pg_namespace n ON n.oid = t.relnamespace
                      JOIN pg_catalog.pg_attribute a ON a.attrelid = t.oid
                     WHERE n.nspname = ? AND t.relname = ? AND a.attname = ?
                       AND a.attnum > 0 AND NOT a.attisdropped
                       AND t.relrowsecurity AND t.relforcerowsecurity
                    SQL);
                if ($probe === false || !$probe->execute([$schema, $table, $column])
                    || !is_array($metadata = $probe->fetch(PDO::FETCH_ASSOC)) || !is_bool($required = $metadata['required'] ?? null)) {
                    throw new LogicException('Scoped table lacks verified RLS metadata.');
                }
                $cached[$key] = $required;
                $this->metadata[$pdo] = $cached;
            }
            if ($context->scopeId === null && ($cached[$key] || !$context->scopeDescriptor->allowsNullableScope())) {
                throw new LogicException('Registered table requires a non-null scope.');
            }
        }
    }
}
