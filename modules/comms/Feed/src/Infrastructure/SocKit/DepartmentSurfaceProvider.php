<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Infrastructure\SocKit;

final class DepartmentSurfaceProvider extends FeedSurfaceProvider
{
    protected const string KIND = 'flexcrm.department-feed';
    protected const string HOST = 'department';
    protected const string LABEL = 'Department feed';
    protected const string CONTOUR = 'department';
}
