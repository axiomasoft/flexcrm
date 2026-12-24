<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Domain;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexChassis\Kernel\Scope\ScopeContext;
use Ramsey\Uuid\Uuid;

/** Request attribute produced by the service's verified identity and org admission boundary. */
final readonly class MessengerAccess
{
    public string $actorId;
    public string $companyId;

    /**
     * @param list<string> $capabilities
     * @param array<string, int|string|null>|null $wireClaims
     * @param array<string, list<string>> $recipientCompanies
     */
    public function __construct(
        public ScopeContext $scope,
        public bool $crossCompanyDirectEnabled,
        public array $capabilities,
        public ?array $wireClaims = null,
        public array $recipientCompanies = [],
    ) {
        if (!$scope->verifyBinding || $scope->binding?->recoveryGeneration === null || $scope->gucPrefix !== 'flexcrm'
            || $scope->scopeGucNoun !== 'company' || $scope->scopeMode->isSystem()
            || $scope->actorId === null || $scope->scopeId === null
            || !in_array($scope->searchPath->schemas[0] ?? '', ['messenger', 'comms'], true)
            || array_diff($scope->searchPath->schemas, ['messenger', 'notifications', 'comms', 'social', 'audit', 'integration', 'ext', 'pg_temp']) !== []
            || !self::validUuid($scope->accountId) || !self::validUuid($scope->scopeId)
            || !self::validUuid($scope->actorId) || !self::validUuid($scope->activeRoleId)
            || !in_array($scope->scopeId, $scope->visibleScopeIds, true)) {
            throw new DomainProblem(ProblemCategory::Authorization, 'messenger.access_denied', 'Messenger access denied.');
        }
        $this->actorId = $scope->actorId;
        $this->companyId = $scope->scopeId;

        foreach (array_merge($scope->visibleScopeIds, ...array_values($recipientCompanies)) as $companyId) {
            if (!self::validUuid($companyId)) {
                throw new DomainProblem(ProblemCategory::Authorization, 'messenger.access_denied', 'Invalid company scope in Messenger access.');
            }
        }
        if ($wireClaims !== null) {
            $expected = [
                'account_id' => $scope->accountId, 'actor_id' => $scope->actorId, 'company_id' => $scope->scopeId,
                'active_role_id' => $scope->activeRoleId, 'incarnation' => $scope->incarnation,
                'company_mode' => $scope->scopeMode->value,
            ];
            if ($scope->activeRoleSlug !== null) {
                $expected['active_role_slug'] = $scope->activeRoleSlug;
            }
            foreach ($expected as $claim => $value) {
                if (($wireClaims[$claim] ?? null) !== $value) {
                    throw new DomainProblem(ProblemCategory::Authorization, 'messenger.access_denied', 'Messenger wire claims mismatch.');
                }
            }
            if (!in_array($wireClaims['issuer_cell'] ?? null, ['messenger', 'comms'], true)) {
                throw new DomainProblem(ProblemCategory::Authorization, 'messenger.access_denied', 'Messenger wire issuer cell mismatch.');
            }
        }
    }

    public function require(string $capability): void
    {
        if (!in_array($capability, $this->capabilities, true)) {
            throw new DomainProblem(ProblemCategory::Authorization, 'messenger.access_denied', 'Missing required Messenger capability.');
        }
    }

    private static function validUuid(?string $value): bool
    {
        return $value !== null && strtolower($value) === $value && Uuid::isValid($value) && strlen($value) === 36;
    }
}
