<?php

declare(strict_types=1);

use FlexCrm\Feed\FeedFeaturesServiceProvider;
use FlexCrm\Modules\Audit\Infrastructure\EventsAuditServiceProvider;
use FlexCrm\Modules\Feed\CompanyFeedServiceProvider;
use FlexCrm\Modules\Feed\Domain\FeedAccess;
use FlexCrm\Modules\Feed\Infrastructure\SocKit\SocKitBindings;
use FlexCrm\Modules\Feed\Presentation\Http\FeedPrincipal;
use Illuminate\Http\Request;

app()->bindIf(FeedPrincipal::class, static fn (): FeedPrincipal => new FeedPrincipal(
    static function (Request $request): ?FeedAccess {
        $admitted = $request->attributes->get(FeedAccess::class);

        return $admitted instanceof FeedAccess ? $admitted : null;
    },
));

return [
    CompanyFeedServiceProvider::class,
    SocKitBindings::class,
    EventsAuditServiceProvider::class,
    FeedFeaturesServiceProvider::class,
];
