<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Domain\Timeline;

enum TimelineVisibility: string
{
    case Record = 'public_to_record';
    case Team = 'internal_team';
    case Finance = 'finance_restricted';
    case PrivateAuthor = 'private_author';

    /** @return list<self> */
    public static function allowed(bool $canViewFinance): array
    {
        $scopes = [self::Record, self::Team, self::PrivateAuthor];
        if ($canViewFinance) {
            $scopes[] = self::Finance;
        }

        return $scopes;
    }
}
