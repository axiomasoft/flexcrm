<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Infrastructure\SocKit;

use SocKit\Panels\Panel;
use SocKit\Panels\PanelProvider;

final class FeedPanelProvider extends PanelProvider
{
    public const string ID = 'flexcrm.social';
    public const array MODULES = ['sockit.posts', 'sockit.groups', 'sockit.reactions'];

    public function panel(Panel $panel): Panel
    {
        return $panel->id(self::ID)->hostTypes('company', 'department', 'group', 'holding')
            ->connection('pgsql')->schema('social')->prefix('sck_')->modules(...self::MODULES);
    }
}
