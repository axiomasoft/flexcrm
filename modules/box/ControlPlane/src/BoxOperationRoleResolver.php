<?php

declare(strict_types=1);

namespace FlexCrm\Box\ControlPlane;

use InvalidArgumentException;

/**
 * Maps ModularBox operation IDs to their single-writer PostgreSQL `<prefix>_runtime` role
 * and canonical schema `search_path`.
 */
final readonly class BoxOperationRoleResolver
{
    /** @var array<string, string> */
    private const array PREFIX_TO_ROLE = [
        'crm.' => 'crm_core_runtime',
        'org.' => 'crm_core_runtime',
        'access.' => 'crm_core_runtime',
        'sales.' => 'crm_core_runtime',
        'tasks.' => 'crm_core_runtime',
        'projects.' => 'crm_core_runtime',
        'boards.' => 'crm_core_runtime',
        'smart_process.' => 'crm_core_runtime',
        'workflows.' => 'crm_core_runtime',
        'calendar.' => 'crm_core_runtime',
        'attendance.' => 'crm_core_runtime',
        'commerce.' => 'crm_core_runtime',
        'sites.' => 'crm_core_runtime',
        'settings.' => 'crm_core_runtime',
        'views.' => 'crm_core_runtime',
        'entities.' => 'crm_core_runtime',
        'files.' => 'office_files_runtime',
        'messenger.' => 'messenger_runtime',
        'notifications.' => 'messenger_runtime',
        'feed.' => 'feed_runtime',
        'audit.' => 'feed_runtime',
        'ai.' => 'ai_gateway_runtime',
        'cms.' => 'cms_runtime',
    ];

    /** @var array<string, string> */
    private const array ROLE_SEARCH_PATHS = [
        'crm_core_runtime' => 'org,access,sales,crm,tasks,smart_process,workflows,calendar,attendance,office_ops,commerce,sites,mod,vert_construction,settings,entities,views,projects,boards,vert_hospitality,pg_temp',
        'office_files_runtime' => 'files,pg_temp',
        'messenger_runtime' => 'messenger,notifications,pg_temp',
        'feed_runtime' => 'feed,audit,integration,pg_temp',
        'ai_gateway_runtime' => 'ai,ai_agt,ai_knk,ai_pxm,pg_temp',
        'cms_runtime' => 'public,pg_temp',
    ];

    public function __construct(
        private bool $cmsEnabled = false,
    ) {}

    public function resolveRole(string $operationId): string
    {
        foreach (self::PREFIX_TO_ROLE as $prefix => $role) {
            if (str_starts_with($operationId, $prefix)) {
                if ($role === 'cms_runtime' && ! $this->cmsEnabled) {
                    throw new InvalidArgumentException(sprintf(
                        'Operation "%s" requires a CMS-enabled ModularBox edition.',
                        $operationId,
                    ));
                }

                return self::assertValidRuntimeRole($role);
            }
        }

        throw new InvalidArgumentException(sprintf(
            'Unable to resolve ModularBox runtime role for operation "%s".',
            $operationId,
        ));
    }

    public function resolveSearchPath(string $runtimeRole): string
    {
        $role = self::assertValidRuntimeRole($runtimeRole);

        return self::ROLE_SEARCH_PATHS[$role]
            ?? throw new InvalidArgumentException(sprintf('Unknown ModularBox runtime role "%s".', $role));
    }

    public static function assertValidRuntimeRole(string $role): string
    {
        if (preg_match('/\A[a-z_][a-z0-9_]*_runtime\z/', $role) !== 1) {
            throw new InvalidArgumentException(sprintf('Unsafe or non-runtime PostgreSQL role identifier: "%s".', $role));
        }

        return $role;
    }
}
