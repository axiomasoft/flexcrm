<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Domain\Wakeup;

use RuntimeException;

final class StaleWakeupLease extends RuntimeException {}
