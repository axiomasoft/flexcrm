<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Infrastructure\Repositories;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Organization\Domain\Problems\OrganizationProblems;
use FlexChassis\Kernel\Money\ZeroFloatAssertion;
use FlexCrm\Modules\Organization\Application\Ports\OrgSettingsRepository;
use FlexCrm\Modules\Organization\Infrastructure\Persistence\PgConnectionResolver;
use InvalidArgumentException;

readonly class PgOrgSettingsRepository implements OrgSettingsRepository
{
    public function __construct(
        private PgConnectionResolver $connections,
    ) {}

    public function upsert(
        string $id,
        string $scopeLevel,
        ?string $companyId,
        ?string $userId,
        string $settingKey,
        mixed $storedValue,
        bool $isSensitive,
        ?string $updatedBy,
    ): void {
        try {
            ZeroFloatAssertion::assertNoFloatsRecursive($storedValue, 'value_json');
        } catch (InvalidArgumentException $e) {
            throw OrganizationProblems::validationFailed($e->getMessage(), previous: $e);
        }

        $conflictTarget = match ($scopeLevel) {
            'account' => "(setting_key) WHERE scope_level = 'account'",
            'company' => "(company_id, setting_key) WHERE scope_level = 'company'",
            'user' => "(company_id, user_id, setting_key) WHERE scope_level = 'user'",
            default => throw OrganizationProblems::validationFailed(sprintf('Invalid scope_level "%s".', $scopeLevel)),
        };

        $encoded = json_encode($storedValue, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        $this->connections->connection()->statement(
            <<<SQL
            INSERT INTO org.org_settings (
                id, scope_level, company_id, user_id, setting_key, value_json, is_sensitive, updated_by, updated_at
            ) VALUES (?, ?, ?, ?, ?, ?::jsonb, ?, ?, clock_timestamp())
            ON CONFLICT {$conflictTarget}
            DO UPDATE SET
                value_json = EXCLUDED.value_json,
                is_sensitive = EXCLUDED.is_sensitive,
                updated_by = EXCLUDED.updated_by,
                updated_at = clock_timestamp()
            SQL,
            [
                $id,
                $scopeLevel,
                $companyId,
                $userId,
                $settingKey,
                $encoded,
                $isSensitive ? 'true' : 'false',
                $updatedBy,
            ],
        );
    }

    /**
     * @return array{
     *     user: ?array{value: mixed, is_sensitive: bool},
     *     company: ?array{value: mixed, is_sensitive: bool},
     *     account: ?array{value: mixed, is_sensitive: bool}
     * }
     */
    public function findCascadeEntries(string $settingKey, ?string $companyId, ?string $userId): array
    {
        $rows = $this->connections->connection()->select(
            <<<'SQL'
            SELECT scope_level, value_json, is_sensitive
              FROM org.org_settings
             WHERE setting_key = ?
               AND (
                   scope_level = 'account'
                   OR (?::uuid IS NOT NULL AND scope_level = 'company' AND company_id = ?::uuid)
                   OR (?::uuid IS NOT NULL AND ?::uuid IS NOT NULL AND scope_level = 'user' AND company_id = ?::uuid AND user_id = ?::uuid)
               )
            SQL,
            [$settingKey, $companyId, $companyId, $companyId, $userId, $companyId, $userId],
            false,
        );

        $result = ['user' => null, 'company' => null, 'account' => null];
        foreach ($rows as $row) {
            $data = (array) $row;
            $scope = (string) $data['scope_level'];
            if (!array_key_exists($scope, $result)) {
                continue;
            }
            $rawJson = $data['value_json'];
            $decoded = is_string($rawJson)
                ? json_decode($rawJson, true, 512, JSON_THROW_ON_ERROR)
                : $rawJson;
            $result[$scope] = [
                'value' => $decoded,
                'is_sensitive' => in_array($data['is_sensitive'], [true, 1, '1', 't'], true),
            ];
        }

        return $result;
    }
}
