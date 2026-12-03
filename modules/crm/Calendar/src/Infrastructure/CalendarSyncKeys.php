<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Infrastructure;

use FlexCrm\Modules\Calendar\Contracts\SyncKeyRing;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Calendar\Domain\Problems\CalendarProblems;

final class CalendarSyncKeys implements SyncKeyRing
{
    public function activeVersion(): int
    {
        $version = filter_var(getenv('FLEXCRM_CALDAV_KEY_VERSION'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (!is_int($version)) {
            throw $this->unavailable();
        }

        return $version;
    }

    public function key(int $version): string
    {
        $configured = getenv('FLEXCRM_CALDAV_KEY_'.$version);
        $key = is_string($configured) ? base64_decode($configured, true) : false;
        if ($key === false || strlen($key) !== SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES) {
            throw $this->unavailable();
        }

        return $key;
    }

    private function unavailable(): DomainProblem
    {
        return CalendarProblems::fromCode('cal.sync.key_unavailable', 503, 'Calendar credential custody is unavailable.');
    }
}
