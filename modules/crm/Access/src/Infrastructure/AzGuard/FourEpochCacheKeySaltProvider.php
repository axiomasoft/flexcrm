<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Infrastructure\AzGuard;

use AzGuard\Contracts\Authorization\EvaluationContext;
use Closure;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Access\Domain\Contracts\EpochFenceRepository;
use FlexCrm\Modules\Access\Domain\ValueObjects\EpochVector;
use Illuminate\Contracts\Container\Container;
use Throwable;

/**
 * Live `AzGuard\Contracts\CacheKeySaltProvider` returning the canonical 7-component 4-epoch salt
 * (`acc`, `cmp`, `role`, `rev`, `pol`, `rol`, `seat`) for O(1) cache invalidation without `KEYS`/`SCAN` (`ADR-N16`, `S05 §2.1`).
 */
final readonly class FourEpochCacheKeySaltProvider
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
                // An inactive frame throws here and falls through. Snapshot epochs are not fence proof.
                $host->snapshot();

                $accountId = (string) ($claims['account_id'] ?? '');
                $companyId = (string) ($claims['company_id'] ?? '');
                $activeRoleId = (string) ($claims['active_role_id'] ?? '');
                $actorId = (string) ($claims['actor_id'] ?? $claims['principal_id'] ?? '');

                if ($accountId !== '' && $actorId !== '') {
                    return $this->saltFromFence($accountId, $companyId, $activeRoleId, $actorId);
                }
            } catch (DomainProblem $problem) {
                throw $problem;
            } catch (Throwable) {
                // FlexCrmAccessContext is inactive outside HTTP/pipeline frames; fall through to EvaluationContext.
            }
        }

        $accountId = (string) ($context->scope()->tenant->id() ?? '');
        $companyId = $context->scope()->context->type() === 'company' ? (string) ($context->scope()->context->id() ?? '') : '';
        $actorId = (string) ($context->actor()->id ?? '');
        $activeRoleId = (string) ($context->role()?->key() ?? '');

        if ($accountId !== '' && $actorId !== '') {
            return $this->saltFromFence($accountId, $companyId, $activeRoleId, $actorId);
        }

        return [
            'acc' => $accountId,
            'cmp' => $companyId,
            'role' => $activeRoleId,
            'rev' => '0',
            'pol' => '0',
            'rol' => '0',
            'seat' => '0',
        ];
    }

    /**
     * @return array{acc: string, cmp: string, role: string, rev: string, pol: string, rol: string, seat: string}
     */
    private function saltFromFence(string $accountId, string $companyId, string $activeRoleId, string $actorId): array
    {
        $vector = $this->epochs?->readVector($accountId, $actorId);
        if ($vector === null) {
            throw self::missingEpochFence();
        }

        return [
            'acc' => $accountId,
            'cmp' => $companyId,
            'role' => $activeRoleId,
            'rev' => self::storedEpoch($vector, 'rev_epoch'),
            'pol' => self::storedEpoch($vector, 'policy_epoch'),
            'rol' => self::storedEpoch($vector, 'role_epoch'),
            'seat' => self::storedEpoch($vector, 'app_seat_epoch'),
        ];
    }

    /**
     * @param array<string, mixed> $vector
     */
    private static function storedEpoch(array $vector, string $key): string
    {
        if (!array_key_exists($key, $vector) || $vector[$key] === null) {
            throw self::missingEpochFence();
        }

        return (string) $vector[$key];
    }

    private static function missingEpochFence(): DomainProblem
    {
        return new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'access.epoch_fence_missing',
            detail: 'Epoch fence vector is missing; refusing to invent epoch 1.',
        );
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
