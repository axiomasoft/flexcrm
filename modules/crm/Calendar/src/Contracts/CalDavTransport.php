<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Contracts;

interface CalDavTransport
{
    public function validateEndpoint(string $endpoint): void;

    /** @return array{cursor:?string,items:list<array{href:string,etag:?string,ical:?string}>,complete:bool} */
    public function pull(string $endpoint, string $credentials, ?string $cursor): array;

    /** @return array{status:int,etag:?string} */
    public function put(string $endpoint, string $credentials, string $href, string $ical, ?string $etag): array;
}
