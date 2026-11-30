<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AccessControl\Application;

use FlexChassis\Kernel\Entitlements\TariffGatePort;
use FlexCrm\Modules\AccessControl\Application\Ports\AuditLogRepositoryPort;
use FlexCrm\Modules\AccessControl\Application\Ports\RoleRepositoryPort;
use FlexCrm\Modules\AccessControl\Application\Services\ActiveRoleSelectionPolicy;
use FlexCrm\Modules\AccessControl\Application\Services\ResourceGrantMatcher;
use FlexCrm\Modules\AccessControl\Contracts\AccessPipelinePort;
use FlexCrm\Modules\AccessControl\Contracts\FieldPolicyEnforcerPort;
use FlexCrm\Modules\AccessControl\Contracts\FieldPolicyMode;
use FlexCrm\Modules\OrgStructure\Contracts\HttpProblemException;
use RuntimeException;

final readonly class AccessExplainService
{
    public const array STAGES = ['Tariff', 'ActiveRole', 'RBAC', 'FLS', 'ACL', 'RLS'];

    public function __construct(
        private AccessPipelinePort $pipeline,
        private RoleRepositoryPort $roles,
        private AuditLogRepositoryPort $auditLogs,
        private FieldPolicyEnforcerPort $fields,
        private TariffGatePort $tariffs,
    ) {}

    public static function featureFor(string $capability): ?string
    {
        return match (true) {
            str_starts_with($capability, 'ai.') => 'ai.mcp.enabled',
            str_starts_with($capability, 'cns.') => 'vert.construction.enabled',
            str_starts_with($capability, 'commerce.catalog.') => 'commerce.catalog.enabled',
            str_starts_with($capability, 'commerce.') => 'commerce.enabled',
            str_starts_with($capability, 'att.') => 'attendance.core.enabled',
            str_starts_with($capability, 'proc.approval.') => 'tasks.approvals',
            str_starts_with($capability, 'proc.definition.') => 'tasks.dynamic_workflows',
            $capability === 'org.company.create' => 'org.holding_mode',
            $capability === 'soc.post.publish_company' => 'soc.announcements.requires_ack',
            default => null,
        };
    }

    public function explain(string $account, int $policyEpoch, string $capability, ?string $field): array
    {
        try {
            $feature = self::featureFor($capability);
            if ($feature !== null && !$this->tariffs->hasFeature($account, $feature, minimumEpoch: $policyEpoch)) {
                return self::trace('tariff_feature_disabled');
            }
            $auth = $this->pipeline->prepare($capability, $field === null ? [] : self::paths($field), $feature);
            if ($field !== null) {
                $action = substr((string) strrchr($capability, '.'), 1);
                $minimum = ResourceGrantMatcher::isReadAction($action)
                    ? FieldPolicyMode::Masked
                    : FieldPolicyMode::ReadWrite;
                if ($auth->fields->mode($field)->rank() < $minimum->rank()) {
                    return self::trace('fls_denied');
                }
            }
            $this->pipeline->execute($auth, static fn (): null => null);

            return self::trace(null, resourceChecked: false);
        } catch (RuntimeException $error) {
            $code = self::extractErrorCode($error);

            return self::trace(match ($code) {
                'tariff_feature_disabled' => 'tariff_feature_disabled',
                'active_role_mismatch', 'role_inactive', 'authorization_stale_revoked' => 'active_role_mismatch',
                'authorization_denied' => 'rbac_denied',
                'field_write_forbidden', 'invalid_query_field' => 'fls_denied',
                default => throw $error,
            });
        }
    }

    public static function paths(string $path): array
    {
        $parts = explode('.', $path);
        $paths = [];
        do {
            $paths[] = implode('.', $parts);
            array_pop($parts);
        } while ($parts !== []);

        return array_reverse($paths);
    }

    public static function trace(?string $reason, bool $resourceChecked = true): array
    {
        $failed = match ($reason) {
            'tariff_feature_disabled' => 0,
            'active_role_mismatch' => 1,
            'rbac_denied' => 2,
            'fls_denied' => 3,
            'acl_denied' => 4,
            'rls_denied' => 5,
            null => count(self::STAGES),
        };
        $trace = [];
        foreach (self::STAGES as $index => $stage) {
            $trace[] = [
                'stage' => $stage,
                'status' => match (true) {
                    !$resourceChecked && $index >= 4 => 'skipped',
                    $index < $failed => 'passed',
                    $index === $failed => 'denied',
                    default => 'skipped',
                },
                'deny_reason' => $index === $failed ? $reason : null,
            ];
        }

        return ['allowed' => $reason === null, 'deny_reason' => $reason, 'trace' => $trace];
    }

    public function effective(array $candidates, string $company, string $role, int $roleRevision, int $policyEpoch): array
    {
        $grants = [];
        foreach (array_unique($candidates) as $capability) {
            try {
                $auth = $this->pipeline->prepare($capability, [], self::featureFor($capability));
            } catch (RuntimeException $error) {
                if (in_array(self::extractErrorCode($error), ['authorization_denied', 'tariff_feature_disabled'], true)) {
                    continue;
                }
                throw $error;
            }
            if ($auth->companyId !== $company || $auth->activeRoleId !== $role
                || $auth->roleRevision !== $roleRevision || $auth->policyEpoch !== $policyEpoch) {
                throw new HttpProblemException('authorization_changed', 409, true);
            }
            $policy = $this->pipeline->execute($auth, fn (object $db): array =>
                $this->roles->matrix($db, $auth->activeRoleId)[$capability]['field_policy']);
            $grants[$capability] = ['data_scope' => $auth->dataScope, 'field_policy' => (object) $policy];
        }
        ksort($grants, SORT_STRING);

        return [
            'permissions' => (object) $grants,
            'ui_capabilities_hash' => ActiveRoleSelectionPolicy::capabilitiesHash($company, $role, $roleRevision, $policyEpoch),
        ];
    }

    public function audit(int $limit, ?string $before): array
    {
        $columns = ['id', 'type', 'subject_type', 'subject_id', 'actor_id', 'occurred_at'];
        $auth = $this->pipeline->prepare('audit.log.view', $columns);

        return $this->pipeline->execute($auth, function (object $db) use ($auth, $columns, $limit, $before): array {
            $rows = $this->auditLogs->fetchCompanyPage($db, $auth->accountId, $auth->companyId, $columns, $limit, $before);
            $page = array_slice($rows, 0, $limit);

            return [
                'data' => array_map(fn (object $row): array => $this->fields->projectRead($auth->fields, [
                    'id' => (string) $row->id,
                    'type' => $row->type,
                    'subject_type' => $row->subject_type,
                    'subject_id' => $row->subject_id,
                    'actor_id' => $row->actor_id,
                    'occurred_at' => $row->occurred_at,
                ]), $page),
                'next_cursor' => count($rows) > $limit ? (string) $page[$limit - 1]->id : null,
            ];
        });
    }

    private static function extractErrorCode(RuntimeException $error): ?string
    {
        if ($error instanceof HttpProblemException) {
            return $error->errorCode;
        }

        return property_exists($error, 'errorCode') && is_string($error->errorCode) ? $error->errorCode : null;
    }
}
