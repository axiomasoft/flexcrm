<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Infrastructure\SocKit;

use SocKit\Panels\Data\PanelId;
use SocKit\Surfaces\Surface;
use SocKit\Surfaces\SurfaceProvider;

abstract class FeedSurfaceProvider extends SurfaceProvider
{
    public function surface(Surface $surface): Surface
    {
        return $surface->panel(new PanelId(FeedPanelProvider::ID))->kind(static::KIND)
            ->host(static::HOST)->label(static::LABEL)->contour(static::CONTOUR)
            ->features('sockit.posts', 'sockit.groups', 'sockit.reactions');
    }
}
