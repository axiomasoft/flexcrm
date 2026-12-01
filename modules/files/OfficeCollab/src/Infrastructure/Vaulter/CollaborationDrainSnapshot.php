<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OfficeCollab\Infrastructure\Vaulter;

use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Contracts\Cache\Factory;
use Vaulter\Collaboration\Configuration\CollaborationOptions;
use Vaulter\Collaboration\Drain\DrainState;

final class CollaborationDrainSnapshot implements Factory
{
    public function store($name = null): Repository
    {
        return new Repository(new ArrayStore());
    }

    public static function forHub(Factory $cache, CollaborationOptions $options, bool $checked): DrainState
    {
        return new DrainState($checked ? new self() : $cache, $options);
    }
}
