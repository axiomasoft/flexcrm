<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Notifications\Infrastructure\Realtime;

use FlexChassis\Wire\Server\AuthorizerInterface;
use FlexChassis\Wire\Server\EpochFenceReaderInterface;

interface NotificationWireAdmission extends AuthorizerInterface, EpochFenceReaderInterface {}
