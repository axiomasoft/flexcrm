<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DynamicProcesses\Domain\Runtime;

enum WorkflowRecord: string
{
    case Template = 'proc_templates';
    case Definition = 'proc_definitions';
    case Draft = 'proc_drafts';
    case Version = 'proc_versions';
    case Instance = 'proc_instances';
    case Token = 'proc_tokens';
    case Step = 'proc_steps';
    case Approval = 'proc_approval_steps';
    case Assignment = 'proc_approval_assignments';
    case Incident = 'proc_incidents';
}
