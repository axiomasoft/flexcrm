<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Infrastructure\SocKit;

final class CompanySurfaceProvider extends FeedSurfaceProvider
{
    protected const string KIND = 'flexcrm.company-feed';
    protected const string HOST = 'company';
    protected const string LABEL = 'Company feed';
    protected const string CONTOUR = 'company';
}
