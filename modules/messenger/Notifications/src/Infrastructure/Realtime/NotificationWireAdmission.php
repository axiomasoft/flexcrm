<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Notifications\Infrastructure\Realtime;

use FlexCMS\Wire\Server\AuthorizerInterface;
use FlexCMS\Wire\Server\EpochFenceReaderInterface;

interface NotificationWireAdmission extends AuthorizerInterface, EpochFenceReaderInterface {}
