<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Domain\Enums;

/**
 * Kind of stage automation rule in `workflows.automation_rules` (`ADR-N25`).
 */
enum AutomationRuleKind: string
{
    case StageTrigger = 'stage_trigger';
    case StageRobots = 'stage_robots';
}
