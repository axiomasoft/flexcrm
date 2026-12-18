<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Infrastructure\SocKit;

use FlexCrm\Modules\Feed\Contracts\FeedUuid;
use SocKit\Surfaces\Data\SurfaceRef;

final class GroupSurfaceProvider extends FeedSurfaceProvider
{
    protected const string KIND = 'flexcrm.group-feed';
    protected const string HOST = 'group';
    protected const string LABEL = 'Group feed';
    protected const string CONTOUR = 'company';

    public static function identify(SurfaceRef $surface, string $company): ?string
    {
        if ($surface->panel->value !== FeedPanelProvider::ID || $surface->kind->value !== self::KIND
            || $surface->host->type !== self::HOST || $surface->incarnation->value !== 1
            || !str_starts_with($surface->host->value, $company.':')) {
            return null;
        }
        $group = substr($surface->host->value, strlen($company) + 1);

        return FeedUuid::isCanonicalLower($group) ? $group : null;
    }
}
