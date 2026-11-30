<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OrgStructure\Application\Ports;

interface ControlPlaneSessionClientPort
{
    public function refuseInsideTransaction(): void;

    /**
     * @param  array<string, string>  $headers
     * @param  array<string, mixed>|null  $body
     * @return array<string, mixed>
     */
    public function request(string $method, string $path, array $headers, ?array $body = null): array;
}
