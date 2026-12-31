<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Notifications\Infrastructure\Realtime;

use Flex\Wire\Server\AuthorizerInterface;
use Flex\Wire\Server\EpochFenceReaderInterface;

interface NotificationWireAdmission extends AuthorizerInterface, EpochFenceReaderInterface {}
