<?php

declare(strict_types=1);

namespace FlexCrm\Sdk\Access;

/** Workspace permissions retain their published set of assignment scopes across SDK upgrades. */
final class PermissionScopes
{
    public const array WORKSPACE = ['account', 'company', 'department', 'resource'];

    private function __construct() {}
}
