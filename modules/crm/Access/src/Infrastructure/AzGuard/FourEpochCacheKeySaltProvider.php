<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Infrastructure\AzGuard;

use AzGuard\Contracts\Authorization\EvaluationContext;
use AzGuard\Contracts\CacheKeySaltProvider;
use Closure;
use FlexCrm\Modules\Access\Domain\Contracts\EpochFenceRepository;
use FlexCrm\Modules\Access\Domain\ValueObjects\EpochVector;
use Illuminate\Contracts\Container\Container;
use Throwable;

/**
 * Live `AzGuard\Contracts\CacheKeySaltProvider` returning the canonical 7-component 4-epoch salt
 * (`acc`, `cmp`, `role`, `rev`, `pol`, `rol`, `seat`) for O(1) cache invalidation without `KEYS`/`SCAN` (`ADR-N16`, `S05 §2.1`).
 */
final readonly class FourEpochCacheKeySaltProvider implements CacheKeySaltProvider
{
    /**
     * @param ?Closure(EvaluationContext): array{account_id: string, company_id: string, active_role_id: string, epochs: EpochVector} $contextResolver
     */
    public function __construct(
        private ?Container $app = null,
        private ?EpochFenceRepository $epochs = null,
        private ?Closure $contextResolver = null,
    ) {}

    /**
     * @return array<string, string>
     */
    public function saltDimensions(EvaluationContext $context): array
    {
        if ($this->contextResolver !== null) {
            $resolved = ($this->contextResolver)($context);

            return $resolved['epochs']->toSaltDimensions(
                $resolved['account_id'],
                $resolved['company_id'],
                $resolved['active_role_id'],
            );
        }

        if ($this->app !== null && $this->app->bound(FlexCrmAccessContext::class)) {
            try {
                $host = $this->app->make(FlexCrmAccessContext::class);
                $claims = $host->claims();
                $snapshot = $host->snapshot();

                $accountId = (string) ($claims['account_id'] ?? '');
                $companyId = (string) ($claims['company_id'] ?? '');
                $activeRoleId = (string) ($claims['active_role_id'] ?? '');
                $actorId = (string) ($claims['actor_id'] ?? $claims['principal_id'] ?? '');

                $vector = ($this->epochs !== null && $accountId !== '' && $actorId !== '')
                    ? $this->epochs->readVector($accountId, $actorId)
                    : null;

                return [
                    'acc' => $accountId,
                    'cmp' => $companyId,
                    'role' => $activeRoleId,
                    'rev' => (string) ($vector['rev_epoch'] ?? $snapshot['rev_epoch'] ?? $snapshot['access_epoch'] ?? 1),
                    'pol' => (string) ($vector['policy_epoch'] ?? $snapshot['policy_epoch'] ?? 1),
                    'rol' => (string) ($vector['role_epoch'] ?? $snapshot['session_epoch'] ?? $snapshot['role_revision'] ?? 1),
                    'seat' => (string) ($vector['app_seat_epoch'] ?? $snapshot['app_seat_epoch'] ?? 1),
                ];
            } catch (Throwable) {
                // FlexCrmAccessContext is inactive outside HTTP/pipeline frames; fall through to EvaluationContext.
            }
        }

        $accountId = (string) ($context->scope()->tenant->id() ?? '');
        $companyId = $context->scope()->context->type() === 'company' ? (string) ($context->scope()->context->id() ?? '') : '';
        $actorId = (string) ($context->actor()->id ?? '');
        $activeRoleId = (string) ($context->role()?->key() ?? '');

        $vector = ($this->epochs !== null && $accountId !== '' && $actorId !== '')
            ? $this->epochs->readVector($accountId, $actorId)
            : null;

        return [
            'acc' => $accountId,
            'cmp' => $companyId,
            'role' => $activeRoleId,
            'rev' => (string) ($vector['rev_epoch'] ?? 0),
            'pol' => (string) ($vector['policy_epoch'] ?? 0),
            'rol' => (string) ($vector['role_epoch'] ?? 0),
            'seat' => (string) ($vector['app_seat_epoch'] ?? 0),
        ];
    }

    /**
     * Computes the canonical SHA-256 suffix for `{authz:<accountId>}:azg:pset:<panel>:<actorId>:<hash>`.
     */
    public static function permissionSetCacheKey(
        string $accountId,
        string $panel,
        string $actorId,
        string $companyId,
        string $activeRoleId,
        EpochVector $epochs,
    ): string {
        $material = implode('|', [
            $accountId,
            $companyId,
            $activeRoleId,
            (string) $epochs->revEpoch,
            (string) $epochs->policyEpoch,
            (string) $epochs->roleEpoch,
            (string) $epochs->appSeatEpoch,
            $epochs->catalogHash,
        ]);

        return sprintf(
            '{authz:%s}:azg:pset:%s:%s:%s',
            $accountId,
            $panel,
            $actorId,
            hash('sha256', $material),
        );
    }
}
