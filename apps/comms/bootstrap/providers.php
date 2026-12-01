<?php

declare(strict_types=1);

use Chatom\Attachments\AttachmentsServiceProvider;
use Chatom\ChatomServiceProvider;
use Chatom\Poll\PollServiceProvider;
use Chatom\VoiceMessage\VoiceMessageServiceProvider;
use Chatom\Webhooks\WebhooksServiceProvider;
use FlexCrm\Modules\Audit\Infrastructure\EventsAuditServiceProvider;
use FlexCrm\Modules\Feed\CompanyFeedServiceProvider;
use FlexCrm\Modules\Feed\Domain\FeedAccess;
use FlexCrm\Modules\Feed\Infrastructure\SocKit\SocKitBindings;
use FlexCrm\Modules\Feed\Presentation\Http\FeedPrincipal;
use FlexCrm\Modules\Messenger\Domain\MessengerAccess;
use FlexCrm\Modules\Messenger\EntityDiscussionsServiceProvider;
use FlexCrm\Modules\Messenger\MessengerServiceProvider;
use Illuminate\Http\Request;

// The cell's locked Composer manifest does not yet include the Audit module.
require_once dirname(__DIR__, 3).'/modules/comms/Audit/src/autoload.php';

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
    SocKitBindings::class,
    EventsAuditServiceProvider::class,
    ChatomServiceProvider::class,
    AttachmentsServiceProvider::class,
    PollServiceProvider::class,
    VoiceMessageServiceProvider::class,
    WebhooksServiceProvider::class,
    MessengerServiceProvider::class,
    EntityDiscussionsServiceProvider::class,
];
