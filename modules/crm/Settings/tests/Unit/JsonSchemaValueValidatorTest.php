<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Settings\Tests\Unit;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Settings\Application\Actions\SetSettingOverrideAction;
use FlexCrm\Modules\Settings\Application\Actions\SetSettingOverrideInput;
use FlexCrm\Modules\Settings\Application\Services\SettingsWarmupService;
use FlexCrm\Modules\Settings\Domain\Contracts\DepartmentHierarchyReader;
use FlexCrm\Modules\Settings\Domain\Contracts\EffectiveSettingsCache;
use FlexCrm\Modules\Settings\Domain\Contracts\SettingDefinitionCatalog;
use FlexCrm\Modules\Settings\Domain\Contracts\SettingOverrideRepository;
use FlexCrm\Modules\Settings\Domain\Services\JsonSchemaValueValidator;
use FlexCrm\Modules\Settings\Domain\Services\SettingsCascadeResolver;
use FlexCrm\Modules\Settings\Infrastructure\Crypto\SodiumSettingSecretCipher;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Sdk\Settings\SettingDefinition;
use FlexCrm\Sdk\Settings\SettingsScopeLevel;
use FlexCrm\Sdk\ValueObjects\UuidV7;
use PHPUnit\Framework\TestCase;

final class JsonSchemaValueValidatorTest extends TestCase
{
    public function test_valid_values_against_draft_2020_12(): void
    {
        $validator = new JsonSchemaValueValidator();

        // 1. Boolean
        $boolDef = new SettingDefinition(
            key: 'sales.deals.auto_assign',
            jsonSchema202012: [
                '$schema' => 'https://json-schema.org/draft/2020-12/schema',
                'type' => 'boolean',
            ],
            defaultValue: true,
        );
        $validator->validate($boolDef, false);
        $validator->validate($boolDef, true);

        // 2. String enum
        $enumDef = new SettingDefinition(
            key: 'org.locale.default',
            jsonSchema202012: [
                '$schema' => 'https://json-schema.org/draft/2020-12/schema',
                'type' => 'string',
                'enum' => ['ru', 'en', 'kk'],
            ],
            defaultValue: 'ru',
        );
        $validator->validate($enumDef, 'ru');
        $validator->validate($enumDef, 'en');

        // 3. Numeric bounds + multipleOf
        $intDef = new SettingDefinition(
            key: 'tasks.sla.reminder_minutes',
            jsonSchema202012: [
                '$schema' => 'https://json-schema.org/draft/2020-12/schema',
                'type' => 'integer',
                'minimum' => 5,
                'maximum' => 1440,
                'multipleOf' => 5,
            ],
            defaultValue: 15,
        );
        $validator->validate($intDef, 5);
        $validator->validate($intDef, 60);
        $validator->validate($intDef, 1440);

        // 4. Draft 2020-12 Object with $defs/$ref and tuple prefixItems
        $complexDef = new SettingDefinition(
            key: 'workflows.retry.policy',
            jsonSchema202012: [
                '$schema' => 'https://json-schema.org/draft/2020-12/schema',
                'type' => 'object',
                'additionalProperties' => false,
                'required' => ['enabled', 'window'],
                'properties' => [
                    'enabled' => ['type' => 'boolean'],
                    'mode' => ['$ref' => '#/$defs/RetryMode'],
                    'window' => [
                        'type' => 'array',
                        'prefixItems' => [
                            ['type' => 'integer', 'minimum' => 1],
                            ['type' => 'string', 'enum' => ['seconds', 'minutes']],
                        ],
                        'items' => false,
                    ],
                ],
                '$defs' => [
                    'RetryMode' => [
                        'type' => 'string',
                        'enum' => ['linear', 'exponential'],
                    ],
                ],
            ],
            defaultValue: ['enabled' => true, 'mode' => 'exponential', 'window' => [30, 'seconds']],
        );

        $validator->validate($complexDef, [
            'enabled' => true,
            'mode' => 'linear',
            'window' => [10, 'minutes'],
        ]);

        self::addToAssertionCount(1);
    }

    public function test_rejects_invalid_type_or_unknown_key(): void
    {
        $validator = new JsonSchemaValueValidator();

        $objectDef = new SettingDefinition(
            key: 'sales.scoring.thresholds',
            jsonSchema202012: [
                '$schema' => 'https://json-schema.org/draft/2020-12/schema',
                'type' => 'object',
                'additionalProperties' => false,
                'required' => ['min_score'],
                'properties' => [
                    'min_score' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 100],
                    'mode' => ['type' => 'string', 'enum' => ['strict', 'advisory']],
                ],
            ],
            defaultValue: ['min_score' => 50, 'mode' => 'strict'],
        );

        // 1. Wrong type + unknown property -> settings.schema_validation_failed with FieldViolation entries
        try {
            $validator->validate($objectDef, [
                'min_score' => 'not-an-integer',
                'unexpected_prop' => true,
            ]);
            self::fail('Expected DomainProblem settings.schema_validation_failed.');
        } catch (DomainProblem $problem) {
            self::assertSame('settings.schema_validation_failed', $problem->errorCode);
            self::assertSame(422, $problem->httpStatus());
            self::assertNotEmpty($problem->violations);
            $pointers = array_map(static fn ($v): string => $v->pointer, $problem->violations);
            self::assertContains('/min_score', $pointers);
            self::assertContains('/unexpected_prop', $pointers);
        }

        // 2. SetSettingOverrideAction rejects unknown setting key (`settings.unknown_key`) and stale OCC version (`settings.version_conflict`, 409)
        $catalog = new class($objectDef) implements SettingDefinitionCatalog {
            public function __construct(private readonly SettingDefinition $def) {}

            public function all(?string $modulePrefix = null): array
            {
                return [$this->def];
            }

            public function page(?string $modulePrefix, ?string $afterKey, int $limit): array
            {
                $items = $this->all($modulePrefix);
                if ($afterKey !== null && $afterKey !== '') {
                    $items = array_values(array_filter(
                        $items,
                        static fn (SettingDefinition $def): bool => strcmp($def->key, $afterKey) > 0,
                    ));
                }

                return [
                    'items' => array_slice($items, 0, max(1, $limit)),
                    'has_more' => count($items) > max(1, $limit),
                ];
            }

            public function moduleCounts(?string $filterPrefix = null): array
            {
                $counts = [];
                foreach ($this->all($filterPrefix) as $definition) {
                    $prefix = explode('.', $definition->key, 2)[0];
                    $counts[$prefix] = ($counts[$prefix] ?? 0) + 1;
                }

                return $counts;
            }

            public function find(string $key): ?SettingDefinition
            {
                return $key === $this->def->key ? $this->def : null;
            }

            public function syncContributors(iterable $contributors): void {}
        };

        $repo = new class implements SettingOverrideRepository {
            /** @var array<string, array<string, mixed>> */
            private array $rows = [];

            public function findCascadeChain(string $key, array $scope): array
            {
                return array_values($this->rows);
            }

            public function findExact(
                string $key,
                SettingsScopeLevel $scopeLevel,
                ?string $scopeRefId,
                ?string $deptPath = null,
                ?string $accountId = null,
                ?string $companyId = null,
            ): ?array {
                return $this->rows[$key.':'.$scopeLevel->value] ?? null;
            }

            public function upsertWithOcc(array $override, ?int $expectedVersion = null): array
            {
                $k = $override['setting_key'].':'.$override['scope_level']->value;
                $existing = $this->rows[$k] ?? null;
                if ($existing === null) {
                    if ($expectedVersion !== null && $expectedVersion > 0) {
                        throw new DomainProblem(\FlexChassis\Kernel\Problem\ProblemCategory::Conflict, 'settings.version_conflict', 'Missing row for OCC.');
                    }
                    $override['version'] = 1;
                    $this->rows[$k] = $override;

                    return $override;
                }
                if ($expectedVersion !== null && $existing['version'] !== $expectedVersion) {
                    throw new DomainProblem(\FlexChassis\Kernel\Problem\ProblemCategory::Conflict, 'settings.version_conflict', 'Version mismatch.');
                }
                $override['version'] = (int) $existing['version'] + 1;
                $this->rows[$k] = $override;

                return $override;
            }

            public function deleteWithOcc(
                string $key,
                SettingsScopeLevel $scopeLevel,
                ?string $scopeRefId,
                ?string $deptPath,
                int $expectedVersion,
                ?string $accountId = null,
                ?string $companyId = null,
            ): bool {
                return true;
            }
        };

        $cache = new class implements EffectiveSettingsCache {
            private int $epoch = 1;

            public function get(string $accountId, string $cacheKey): ?array
            {
                return null;
            }

            public function put(string $accountId, string $cacheKey, array $setting, int $ttlSeconds = 300, ?int $epoch = null): void {}

            public function invalidateAccount(string $accountId): int
            {
                return ++$this->epoch;
            }

            public function currentEpoch(string $accountId): int
            {
                return $this->epoch;
            }
        };

        $deptReader = new class implements DepartmentHierarchyReader {
            public function getDeptPath(string $companyId, string $departmentId): ?string
            {
                return 'hq.sales';
            }
        };

        $action = new SetSettingOverrideAction(
            definitions: $catalog,
            overrides: $repo,
            secretCipher: new SodiumSettingSecretCipher([1 => random_bytes(32)], 1),
            departmentHierarchy: $deptReader,
            cascadeResolver: new SettingsCascadeResolver(),
            schemaValidator: $validator,
            warmupService: new SettingsWarmupService($cache),
        );

        $accountUuid = UuidV7::fromString('0194f3a0-0001-7000-8000-000000000001');
        $companyUuid = UuidV7::fromString('0194f3a0-0002-7000-8000-000000000002');
        $actorUuid = UuidV7::fromString('0194f3a0-0003-7000-8000-000000000003');
        $opUuid = UuidV7::fromString('0194f3a0-0004-7000-8000-000000000004');

        $ctx = new OperationContext(
            accountId: $accountUuid,
            activeCompanyId: $companyUuid,
            companyMode: 'single',
            visibleCompanyIds: [$companyUuid->value],
            actorUserId: $actorUuid,
            activeRoleId: null,
            orgScopeLtree: 'hq.sales',
            licensedAppSlots: ['plan:base'],
            policyEpoch: 1,
            operationId: $opUuid,
            idempotencyKey: 'idem-settings-test-1',
            traceparent: '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01',
            deadlineMonotonicNs: hrtime(true) + 5_000_000_000,
            channel: 'mcp',
        );

        // Unknown setting key -> `settings.unknown_key` (404)
        try {
            $ignored = $action->execute(
                SetSettingOverrideInput::fromValue('sales.nonexistent.key', SettingsScopeLevel::COMPANY, ['min_score' => 10]),
                $ctx,
            );
            unset($ignored);
            self::fail('Expected settings.unknown_key.');
        } catch (DomainProblem $problem) {
            self::assertSame('settings.unknown_key', $problem->errorCode);
            self::assertSame(404, $problem->httpStatus());
        }

        // Initial write v1 -> v2, then stale expectedVersion=1 -> `settings.version_conflict` (409)
        $first = $action->execute(
            SetSettingOverrideInput::fromValue($objectDef->key, SettingsScopeLevel::COMPANY, ['min_score' => 40, 'mode' => 'strict']),
            $ctx,
        );
        self::assertSame(1, $first->version);

        $second = $action->execute(
            SetSettingOverrideInput::fromValue($objectDef->key, SettingsScopeLevel::COMPANY, ['min_score' => 75, 'mode' => 'advisory'], expectedVersion: 1),
            $ctx,
        );
        self::assertSame(2, $second->version);

        try {
            $ignored = $action->execute(
                SetSettingOverrideInput::fromValue($objectDef->key, SettingsScopeLevel::COMPANY, ['min_score' => 80], expectedVersion: 1),
                $ctx,
            );
            unset($ignored);
            self::fail('Expected settings.version_conflict on stale version.');
        } catch (DomainProblem $problem) {
            self::assertSame('settings.version_conflict', $problem->errorCode);
            self::assertSame(409, $problem->httpStatus());
        }
    }
}
