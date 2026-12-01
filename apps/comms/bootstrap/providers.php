<?php

declare(strict_types=1);

use Chatom\Attachments\AttachmentsServiceProvider;
use Chatom\ChatomServiceProvider;
use Chatom\Poll\PollServiceProvider;
use Chatom\VoiceMessage\VoiceMessageServiceProvider;
use Chatom\Webhooks\WebhooksServiceProvider;
use FlexCrm\Modules\Audit\Infrastructure\EventsAuditServiceProvider;
use FlexCrm\Modules\Messenger\EntityDiscussionsServiceProvider;
use FlexCrm\Modules\Messenger\MessengerServiceProvider;

// The cell's locked Composer manifest does not yet include the Audit module.
require_once dirname(__DIR__, 3).'/modules/comms/Audit/src/autoload.php';

return [
    EventsAuditServiceProvider::class,
    ChatomServiceProvider::class,
    AttachmentsServiceProvider::class,
    PollServiceProvider::class,
    VoiceMessageServiceProvider::class,
    WebhooksServiceProvider::class,
    MessengerServiceProvider::class,
    EntityDiscussionsServiceProvider::class,
];
