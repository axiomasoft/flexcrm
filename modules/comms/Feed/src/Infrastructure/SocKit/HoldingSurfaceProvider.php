<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Infrastructure\SocKit;

final class HoldingSurfaceProvider extends FeedSurfaceProvider
{
    protected const string KIND = 'flexcrm.holding-feed';
    protected const string HOST = 'holding';
    protected const string LABEL = 'Holding feed';
    protected const string CONTOUR = 'holding';
}
