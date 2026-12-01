<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Domain;

final class CalendarAclResolver
{
    public const int BUSY = 10;
    public const int VIEW = 20;
    public const int EDIT = 30;

    public function rank(object $calendar, string $actor, string $company, int $shareRank = 0): int
    {
        if ($actor === '') {
            return 0;
        }
        if ($calendar->owner_user_id === $actor) {
            return $calendar->company_id === $company ? self::EDIT : self::VIEW;
        }
        $default = $calendar->company_id === $company ? match ($calendar->company_default_acl) {
            'view_busy' => self::BUSY,
            'view' => self::VIEW,
            'edit' => $calendar->kind === 'personal' ? self::VIEW : self::EDIT,
            default => 0,
        } : 0;

        return max($default, $calendar->company_id === $company ? $shareRank : min($shareRank, self::VIEW));
    }
}
