<?php

declare(strict_types=1);

namespace FlexCrm\Sdk\Entitlements;

/** Keys signed by provisioning must match both operation declarations and runtime checks. */
final class TaskEntitlements
{
    public const string DYNAMIC_WORKFLOWS = 'tasks.dynamic_workflows.enabled';

    private function __construct() {}
}
