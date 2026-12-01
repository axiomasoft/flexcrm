<?php

declare(strict_types=1);

use Chatom\Attachments\AttachmentsServiceProvider;
use Chatom\ChatomServiceProvider;
use Chatom\Poll\PollServiceProvider;
use Chatom\VoiceMessage\VoiceMessageServiceProvider;
use FlexCrm\Feed\FeedFeaturesServiceProvider;
use FlexCrm\Modules\Audit\Infrastructure\EventsAuditServiceProvider;
use FlexCrm\Modules\Feed\CompanyFeedServiceProvider;
use FlexCrm\Modules\Feed\Domain\FeedAccess;
use FlexCrm\Modules\Feed\Infrastructure\Providers\CompanyFeedServiceProvider as FeedInfrastructureServiceProvider;
use FlexCrm\Modules\Feed\Infrastructure\SocKit\SocKitBindings;
use FlexCrm\Modules\Feed\Presentation\Http\FeedPrincipal;
use FlexCrm\Modules\Messenger\Domain\MessengerAccess;
use Illuminate\Http\Request;

app()->bindIf(FeedPrincipal::class, static fn (): FeedPrincipal => new FeedPrincipal(
    static function (Request $request): ?FeedAccess {
        $admitted = $request->attributes->get(MessengerAccess::class);

        return $admitted instanceof MessengerAccess
            ? new FeedAccess($admitted->scope, $admitted->capabilities, $admitted->wireClaims)
            : null;
    },
));

return [
    CompanyFeedServiceProvider::class,
    FeedInfrastructureServiceProvider::class,
    SocKitBindings::class,
    EventsAuditServiceProvider::class,
    ChatomServiceProvider::class,
    AttachmentsServiceProvider::class,
    PollServiceProvider::class,
    VoiceMessageServiceProvider::class,
    FeedFeaturesServiceProvider::class,
];
