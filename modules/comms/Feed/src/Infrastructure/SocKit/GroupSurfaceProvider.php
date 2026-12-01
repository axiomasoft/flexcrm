<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Infrastructure\SocKit;

final class GroupSurfaceProvider extends FeedSurfaceProvider
{
    protected const string KIND = 'flexcrm.group-feed';
    protected const string HOST = 'group';
    protected const string LABEL = 'Group feed';
    protected const string CONTOUR = 'company';
}
