<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SavedViews\Domain\ValueObjects;

/**
 * Supported SavedViews display modes (`04-crm-platform-and-workflows-ddl.md`).
 */
enum ViewType: string
{
    case Board = 'board';
    case List = 'list';
    case Gantt = 'gantt';
    case Calendar = 'calendar';
    case ScrumBacklog = 'scrum_backlog';
}
