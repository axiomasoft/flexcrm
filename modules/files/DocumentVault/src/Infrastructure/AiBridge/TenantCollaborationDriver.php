<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\AiBridge;

use InvalidArgumentException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Vaulter\Documents\Contracts\CollaborationProtocolDriver;
use Vaulter\Documents\Data\Collaboration\{CollaborationGrant, CollaborationMode, CollaborationSession};

final readonly class TenantCollaborationDriver implements CollaborationProtocolDriver
{
    /** @param array<string, int> $expectedVector Trusted vector from the Office authorization step. */
    public function __construct(
        private CollaborationProtocolDriver $driver,
        private OfficeExecutionScope $scope,
        private TariffEntitlementRestriction $tariffs,
        private OfficeAccessAuthority $authority,
        private array $expectedVector,
    ) {
        if (!in_array($driver->protocol(), ['yjs', 'univer-sheets'], true)) {
            throw new InvalidArgumentException('Unsupported Office collaboration protocol.');
        }
    }

    public function protocol(): string { return $this->driver->protocol(); }

    public function version(): string { return $this->driver->version(); }

    public function supportsState(string $documentType, string $stateFormat, int $schemaVersion, bool $hasCheckpoint, CollaborationMode $mode): bool
    {
        return $this->driver->supportsState($documentType, $stateFormat, $schemaVersion, $hasCheckpoint, $mode);
    }

    public function issueSession(CollaborationGrant $grant): CollaborationSession
    {
        $principal = $this->scope->current();
        $this->tariffs->assert($principal, $principal->context);
        if ($grant->tenant !== $principal->context->tenantId || (string) $grant->principal->id !== $principal->scope->actorId
            || $grant->protocol !== $this->protocol()) {
            throw new AccessDeniedHttpException('office_collaboration_forbidden');
        }
        $live = $this->authority->collaborationVector($principal, $grant);
        $mode = $this->authority->writeMode($principal, $grant);
        if ($mode === null || $mode === 'journal' || $live === null || !self::matchesVector($this->expectedVector, $live)) {
            throw new AccessDeniedHttpException('office_collaboration_forbidden');
        }

        return $this->driver->issueSession($grant);
    }

    public static function matchesVector(array $expected, array $live): bool
    {
        if (count($expected) !== 4 || count($live) !== 4) {
            return false;
        }
        foreach (['drive', 'node', 'subject', 'global'] as $key) {
            $version = $expected[$key] ?? null;
            if (!is_int($version) || $version < 0 || $version > 9_007_199_254_740_991 || ($live[$key] ?? null) !== $version) {
                return false;
            }
        }

        return true;
    }
}
