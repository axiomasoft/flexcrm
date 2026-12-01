<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Infrastructure\SocKit;

final class AnnouncementSurfaceProvider extends FeedSurfaceProvider
{
    protected const string KIND = 'flexcrm.announcements';
    protected const string HOST = 'company';
    protected const string LABEL = 'Announcements';
    protected const string CONTOUR = 'company';
}
