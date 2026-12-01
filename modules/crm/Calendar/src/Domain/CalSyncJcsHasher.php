<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Domain;

use FlexCrm\Modules\Calendar\Contracts\CanonicalCalendarJson;

final readonly class CalSyncJcsHasher
{
    public function __construct(private CanonicalCalendarJson $canonicalizer) {}

    public function hash(array $semantics): string
    {
        return $this->canonicalizer->digest($semantics);
    }

    public function isEcho(string $hash, ?string $etag, ?string $previousHash, ?string $pushedEtag): bool
    {
        return ($previousHash !== null && hash_equals($previousHash, $hash))
            || ($etag !== null && $pushedEtag !== null && hash_equals($pushedEtag, $etag));
    }
}
