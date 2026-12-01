<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Infrastructure;

use Sabre\DAV\Exception\Forbidden;
use Sabre\DAV\PropPatch;
use Sabre\DAVACL\PrincipalBackend\BackendInterface;

final readonly class ScopedCaldavPrincipalBackend implements BackendInterface
{
    public function __construct(private string $actor) {}

    public function getPrincipalsByPrefix($prefixPath): array
    {
        return $prefixPath === 'principals' ? [['uri' => 'principals/'.$this->actor]] : [];
    }

    public function getPrincipalByPath($path): ?array
    {
        return $path === 'principals/'.$this->actor ? ['uri' => $path] : null;
    }

    public function updatePrincipal($path, PropPatch $propPatch): void
    {
        throw new Forbidden();
    }

    public function searchPrincipals($prefixPath, array $searchProperties, $test = 'allof'): array
    {
        return [];
    }

    public function findByUri($uri, $principalPrefix): ?string
    {
        return null;
    }

    public function getGroupMemberSet($principal): array
    {
        return [];
    }

    public function getGroupMembership($principal): array
    {
        return [];
    }

    public function setGroupMemberSet($principal, array $members): void
    {
        throw new Forbidden();
    }
}
