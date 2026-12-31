<?php

declare(strict_types=1);

use FlexCrm\Box\BridgeSitesFlexCms\BridgeSitesFlexCmsServiceProvider;
use FlexCrm\Box\ControlPlane\BoxControlPlaneServiceProvider;
use FlexCrm\Box\Providers\BoxRuntimeServiceProvider;

return [
    BoxControlPlaneServiceProvider::class,
    BridgeSitesFlexCmsServiceProvider::class,
    BoxRuntimeServiceProvider::class,
];
