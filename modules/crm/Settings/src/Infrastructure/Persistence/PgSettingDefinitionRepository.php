<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Settings\Infrastructure\Persistence;

use Closure;
use FlexChassis\Kernel\Database\TenantSqlTransaction;
use FlexChassis\Kernel\Database\TransactionState;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\Settings\Domain\Contracts\SettingDefinitionCatalog;
use FlexCrm\Sdk\Attributes\ExposeWire;
use FlexCrm\Sdk\Settings\ModuleSettingsContributor;
use FlexCrm\Sdk\Settings\SettingDefinition;
use FlexCrm\Sdk\Settings\SettingsScopeLevel;
use Illuminate\Database\ConnectionInterface;

final class PgSettingDefinitionRepository implements SettingDefinitionCatalog
{
    /**
     * Cap for {@see all()}, which has no caller-supplied page size. Past this, callers must use {@see page()}.
     */
    private const int MAX_UNPAGED_CATALOG = 200;

    /** @var array<string, SettingDefinition> */
    private array $aotDefinitions = [];

    /**
     * @param iterable<ModuleSettingsContributor> $contributors
     * @param ConnectionInterface|(Closure(): ?ConnectionInterface)|null $db
     * @param (Closure(): ?ScopeContext)|null $scopeResolver
     * @param (Closure(): ?int)|null $wireRemainingBudgetMsProbe
     */
    public function __construct(
        iterable $contributors = [],
        private readonly ConnectionInterface|Closure|null $db = null,
        private readonly ?Closure $scopeResolver = null,
        private readonly ?Closure $wireRemainingBudgetMsProbe = null,
    ) {
        foreach ($contributors as $contributor) {
            foreach ($contributor->settings() as $definition) {
                $this->aotDefinitions[$definition->key] = $definition;
            }
        }
    }

    public function all(?string $modulePrefix = null): array
    {
        $page = $this->page($modulePrefix, null, self::MAX_UNPAGED_CATALOG);
        if ($page['has_more']) {
            throw new DomainProblem(
                category: ProblemCategory::Unavailable,
                errorCode: 'settings.catalog_unbounded',
                detail: 'Setting definition catalog is too large to load without a bounded page.',
            );
        }

        return $page['items'];
    }

    public function page(?string $modulePrefix, ?string $afterKey, int $limit): array
    {
        if ($limit < 1 || $limit > self::MAX_UNPAGED_CATALOG) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'settings.catalog_unbounded',
                detail: sprintf('Setting definition page size must be between 1 and %d.', self::MAX_UNPAGED_CATALOG),
            );
        }

        $this->assertWireDeadlineBudget();

        $after = ($afterKey !== null && $afterKey !== '') ? $afterKey : null;
        $window = $limit + 1;
        $merged = array_slice($this->filteredAot($modulePrefix, $after), 0, $window);

        $conn = $this->resolveConnection();
        if ($conn !== null) {
            $like = self::likePrefixPattern($modulePrefix);
            $rows = $this->selectRows(
                $conn,
                <<<'SQL'
                SELECT setting_key, owner_module, json_schema::text AS json_schema,
                       allowed_scopes::text AS allowed_scopes, is_secret, default_value::text AS default_value
                  FROM settings.setting_definitions
                 WHERE (?::text IS NULL OR setting_key LIKE ? ESCAPE '\')
                   AND (?::text IS NULL OR (setting_key COLLATE "C") > (?::text COLLATE "C"))
                 ORDER BY setting_key COLLATE "C" ASC
                 LIMIT ?::int
                SQL,
                [$like, $like, $after, $after, $window],
            );

            foreach ($rows as $row) {
                $hydrated = self::hydrateDefinition($row);
                if (
                    $hydrated === null
                    || isset($this->aotDefinitions[$hydrated->key])
                    || ! self::matchesPrefix($hydrated->key, $modulePrefix)
                    || ($after !== null && strcmp($hydrated->key, $after) <= 0)
                ) {
                    continue;
                }
                $merged[] = $hydrated;
            }
        }

        usort($merged, static fn (SettingDefinition $a, SettingDefinition $b): int => strcmp($a->key, $b->key));

        return [
            'items' => array_slice($merged, 0, $limit),
            'has_more' => count($merged) > $limit,
        ];
    }

    public function moduleCounts(?string $filterPrefix = null): array
    {
        $this->assertWireDeadlineBudget();

        $counts = [];
        foreach ($this->filteredAot($filterPrefix, null) as $definition) {
            $prefix = explode('.', $definition->key, 2)[0];
            $counts[$prefix] = ($counts[$prefix] ?? 0) + 1;
        }

        $conn = $this->resolveConnection();
        if ($conn === null) {
            return $counts;
        }

        $like = self::likePrefixPattern($filterPrefix);
        $rows = $this->selectRows(
            $conn,
            <<<'SQL'
            SELECT split_part(setting_key, '.', 1) AS module_prefix,
                   COUNT(*)::int AS definitions_count
              FROM settings.setting_definitions
             WHERE NOT (setting_key = ANY(?::text[]))
               AND (?::text IS NULL OR setting_key LIKE ? ESCAPE '\')
             GROUP BY 1
            SQL,
            [self::pgTextArray(array_keys($this->aotDefinitions)), $like, $like],
        );

        foreach ($rows as $row) {
            $data = is_object($row) ? get_object_vars($row) : (is_array($row) ? $row : null);
            if ($data === null) {
                continue;
            }
            $prefix = $data['module_prefix'] ?? null;
            if (! is_string($prefix) || $prefix === '') {
                continue;
            }
            $counts[$prefix] = ($counts[$prefix] ?? 0) + (int) ($data['definitions_count'] ?? 0);
        }

        return $counts;
    }

    public function find(string $key): ?SettingDefinition
    {
        if ($key === '') {
            return null;
        }

        if (isset($this->aotDefinitions[$key])) {
            return $this->aotDefinitions[$key];
        }

        $this->assertWireDeadlineBudget();

        $conn = $this->resolveConnection();
        if ($conn === null) {
            return null;
        }

        $scope = $this->scopeResolver !== null ? ($this->scopeResolver)() : null;
        $row = ($scope instanceof ScopeContext && ! TransactionState::isOpen($conn))
            ? TenantSqlTransaction::readOnly(
                $conn,
                $scope,
                static fn (ConnectionInterface $txDb): mixed => $txDb->selectOne(
                    <<<'SQL'
                    SELECT setting_key, owner_module, json_schema::text AS json_schema,
                           allowed_scopes::text AS allowed_scopes, is_secret, default_value::text AS default_value
                      FROM settings.setting_definitions
                     WHERE setting_key = ?
                    SQL,
                    [$key],
                    false,
                ),
            )
            : $conn->selectOne(
                <<<'SQL'
                SELECT setting_key, owner_module, json_schema::text AS json_schema,
                       allowed_scopes::text AS allowed_scopes, is_secret, default_value::text AS default_value
                  FROM settings.setting_definitions
                 WHERE setting_key = ?
                SQL,
                [$key],
                false,
            );

        return $row === null ? null : self::hydrateDefinition($row);
    }

    public function syncContributors(iterable $contributors): void
    {
        $definitionsToSync = [];
        foreach ($contributors as $contributor) {
            foreach ($contributor->settings() as $definition) {
                $this->aotDefinitions[$definition->key] = $definition;
                $definitionsToSync[] = $definition;
            }
        }

        $conn = $this->resolveConnection();
        if ($conn === null || $definitionsToSync === []) {
            return;
        }

        $this->assertWireDeadlineBudget();

        $scope = $this->scopeResolver !== null ? ($this->scopeResolver)() : null;
        if ($scope instanceof ScopeContext && ! TransactionState::isOpen($conn)) {
            TenantSqlTransaction::run(
                $conn,
                $scope,
                static function (ConnectionInterface $txDb) use ($definitionsToSync): void {
                    foreach ($definitionsToSync as $def) {
                        self::upsertDefinitionRow($txDb, $def);
                    }
                },
            );

            return;
        }

        foreach ($definitionsToSync as $def) {
            self::upsertDefinitionRow($conn, $def);
        }
    }

    /**
     * @return list<SettingDefinition>
     */
    private function filteredAot(?string $modulePrefix, ?string $afterKey): array
    {
        $items = [];
        foreach ($this->aotDefinitions as $definition) {
            if (! self::matchesPrefix($definition->key, $modulePrefix)) {
                continue;
            }
            if ($afterKey !== null && strcmp($definition->key, $afterKey) <= 0) {
                continue;
            }
            $items[] = $definition;
        }

        usort($items, static fn (SettingDefinition $a, SettingDefinition $b): int => strcmp($a->key, $b->key));

        return $items;
    }

    private static function matchesPrefix(string $key, ?string $modulePrefix): bool
    {
        if ($modulePrefix === null || $modulePrefix === '') {
            return true;
        }

        return str_starts_with($key, rtrim($modulePrefix, '.').'.');
    }

    private static function likePrefixPattern(?string $modulePrefix): ?string
    {
        if ($modulePrefix === null || $modulePrefix === '') {
            return null;
        }

        $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], rtrim($modulePrefix, '.'));

        return $escaped.'.%';
    }

    /**
     * @param list<string> $values
     */
    private static function pgTextArray(array $values): string
    {
        if ($values === []) {
            return '{}';
        }

        $encoded = [];
        foreach ($values as $value) {
            $encoded[] = '"'.str_replace(['\\', '"'], ['\\\\', '\\"'], $value).'"';
        }

        return '{'.implode(',', $encoded).'}';
    }

    /**
     * @param list<mixed> $bindings
     * @return list<mixed>
     */
    private function selectRows(ConnectionInterface $conn, string $sql, array $bindings): array
    {
        $scope = $this->scopeResolver !== null ? ($this->scopeResolver)() : null;
        if ($scope instanceof ScopeContext && ! TransactionState::isOpen($conn)) {
            return TenantSqlTransaction::readOnly(
                $conn,
                $scope,
                static fn (ConnectionInterface $txDb): array => $txDb->select($sql, $bindings, false),
            );
        }

        return $conn->select($sql, $bindings, false);
    }

    private static function upsertDefinitionRow(ConnectionInterface $db, SettingDefinition $def): void
    {
        $ownerModule = explode('.', $def->key, 2)[0];
        $allowedScopes = [];
        foreach (SettingsScopeLevel::cases() as $level) {
            if ($level->value >= $def->minEditableLevel->value && $level->value <= $def->maxOverrideLevel->value) {
                $allowedScopes[] = strtolower($level->name);
            }
        }
        $pgScopesArray = '{'.implode(',', $allowedScopes).'}';

        $db->statement(
            <<<'SQL'
            INSERT INTO settings.setting_definitions (
                setting_key, owner_module, json_schema, allowed_scopes, is_secret, default_value, updated_at
            ) VALUES (?, ?, ?::jsonb, ?::text[], ?, ?::jsonb, now())
            ON CONFLICT (setting_key) DO UPDATE SET
                owner_module = EXCLUDED.owner_module,
                json_schema = EXCLUDED.json_schema,
                allowed_scopes = EXCLUDED.allowed_scopes,
                is_secret = EXCLUDED.is_secret,
                default_value = EXCLUDED.default_value,
                updated_at = now()
            SQL,
            [
                $def->key,
                $ownerModule,
                json_encode($def->jsonSchema202012, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                $pgScopesArray,
                $def->secret,
                json_encode($def->defaultValue, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            ],
        );
    }

    private static function hydrateDefinition(mixed $row): ?SettingDefinition
    {
        $data = is_object($row) ? get_object_vars($row) : (is_array($row) ? $row : null);
        if ($data === null) {
            return null;
        }

        $key = $data['setting_key'] ?? null;
        $rawSchema = $data['json_schema'] ?? null;
        $rawAllowed = $data['allowed_scopes'] ?? null;
        $isSecret = (bool) ($data['is_secret'] ?? false);
        $rawDefault = $data['default_value'] ?? 'null';

        if (! is_string($key) || ! is_string($rawSchema)) {
            return null;
        }

        $decodedSchema = json_decode($rawSchema, true, 64, JSON_THROW_ON_ERROR);
        if (! is_array($decodedSchema)) {
            return null;
        }

        /** @var array<string, mixed> $typedSchema */
        $typedSchema = [];
        foreach ($decodedSchema as $k => $v) {
            if (is_string($k)) {
                $typedSchema[$k] = $v;
            }
        }

        [$minLevel, $maxLevel] = self::parseScopeBounds($rawAllowed);
        $defaultValue = is_string($rawDefault) ? json_decode($rawDefault, true, 64, JSON_THROW_ON_ERROR) : $rawDefault;

        return new SettingDefinition(
            key: $key,
            jsonSchema202012: $typedSchema,
            defaultValue: $defaultValue,
            minEditableLevel: $minLevel,
            maxOverrideLevel: $maxLevel,
            secret: $isSecret,
            clientVisible: ! $isSecret,
        );
    }

    /**
     * @return array{0: SettingsScopeLevel, 1: SettingsScopeLevel}
     */
    private static function parseScopeBounds(mixed $rawAllowed): array
    {
        $tokens = [];
        if (is_string($rawAllowed)) {
            $trimmed = trim($rawAllowed, '{}');
            if ($trimmed !== '') {
                $tokens = explode(',', $trimmed);
            }
        } elseif (is_array($rawAllowed)) {
            $tokens = $rawAllowed;
        }

        $levels = [];
        foreach ($tokens as $tok) {
            if (! is_string($tok)) {
                continue;
            }
            $mapped = self::scopeFromName(trim($tok, '" '));
            if ($mapped !== null) {
                $levels[] = $mapped;
            }
        }

        if ($levels === []) {
            return [SettingsScopeLevel::ACCOUNT, SettingsScopeLevel::USER];
        }

        usort($levels, static fn (SettingsScopeLevel $a, SettingsScopeLevel $b): int => $a->value <=> $b->value);

        return [$levels[0], $levels[count($levels) - 1]];
    }

    private static function scopeFromName(string $name): ?SettingsScopeLevel
    {
        return match (strtolower($name)) {
            'system' => SettingsScopeLevel::SYSTEM,
            'plan_app' => SettingsScopeLevel::PLAN_APP,
            'account' => SettingsScopeLevel::ACCOUNT,
            'company' => SettingsScopeLevel::COMPANY,
            'department' => SettingsScopeLevel::DEPARTMENT,
            'active_role' => SettingsScopeLevel::ACTIVE_ROLE,
            'user' => SettingsScopeLevel::USER,
            default => null,
        };
    }

    private function resolveConnection(): ?ConnectionInterface
    {
        if ($this->db instanceof ConnectionInterface) {
            return $this->db;
        }

        if ($this->db instanceof Closure) {
            $resolved = ($this->db)();

            return $resolved instanceof ConnectionInterface ? $resolved : null;
        }

        return null;
    }

    private function assertWireDeadlineBudget(): void
    {
        if ($this->wireRemainingBudgetMsProbe === null) {
            return;
        }

        $remainingMs = ($this->wireRemainingBudgetMsProbe)();
        if ($remainingMs !== null && $remainingMs < ExposeWire::MIN_RECEIVER_BUDGET_MS) {
            throw new DomainProblem(
                category: ProblemCategory::Timeout,
                errorCode: 'settings.deadline_exceeded',
                detail: sprintf(
                    'Wire deadline budget (%dms) is below minimum receiver reserve (%dms).',
                    $remainingMs,
                    ExposeWire::MIN_RECEIVER_BUDGET_MS,
                ),
            );
        }
    }
}
