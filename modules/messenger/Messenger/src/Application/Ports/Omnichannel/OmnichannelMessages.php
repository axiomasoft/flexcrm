<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Ports\Omnichannel;

use FlexCrm\Modules\Messenger\Domain\Omnichannel\OmnichannelMessageKind;

interface OmnichannelMessages
{
    public function findBinding(string $company, string $binding): ?object;

    /** @return list<object> */
    public function listBindings(string $company, ?string $cursor, int $limit): array;

    public function project(string $company, array $message, OmnichannelMessageKind $kind): void;

    public function queueReply(string $company, object $binding, array $message): void;
}
