<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Infrastructure\AzGuard;

use AzGuard\Contracts\Sources\FencesReads;
use AzGuard\Kernel\Decision\StateToken;
use AzGuard\Kernel\Identity\TenantRef;
use AzGuard\Panels\Panel;
use Closure;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Access\Domain\Contracts\EpochFenceRepository;

/**
 * Live `AzGuard\Contracts\Sources\FencesReads` guarding dynamic authority reads with a 4-epoch `StateToken`
 * and bounded retry loop (up to 3 attempts, failing closed with `access.consistency_error`) (`ADR-N16`, `S05 §2.1`).
 */
final readonly class EpochFenceReadGuard implements FencesReads
{
    public const string SOURCE_ID = 'flexcrm.epoch_fence';
    public const int MAX_FENCE_ATTEMPTS = 3;

    /**
     * @param ?Closure(): ?string $actorIdResolver Standalone adapter without a tenant SQL frame.
     * @param ?Closure(string): ?array{actor_id:string, identity:string, revision:string} $admittedScopeResolver
     */
    public function __construct(
        private EpochFenceRepository $epochs,
        private ?Closure $actorIdResolver = null,
        private string $storageId = 'default',
        private string $incarnation = 'flexcrm-v1',
        private ?Closure $admittedScopeResolver = null,
    ) {}

    public function id(): string
    {
        return self::SOURCE_ID;
    }

    public function state(Panel $panel, TenantRef $tenant): StateToken
    {
        return $this->capture($panel, $tenant)[0];
    }

    /** @return array{StateToken, string} */
    private function capture(Panel $panel, TenantRef $tenant): array
    {
        $accountId = $tenant->id();
        if ($tenant->type() !== 'account' || !is_string($accountId) || $accountId === '') {
            throw self::unavailable();
        }
        if ($this->admittedScopeResolver !== null) {
            $admission = ($this->admittedScopeResolver)($accountId) ?? throw self::unavailable();
            $actorId = $admission['actor_id'];
            $identity = $admission['identity'];
            $revision = $admission['revision'];
        } else {
            $actorId = $this->actorIdResolver !== null ? ($this->actorIdResolver)() : null;
            $identity = $actorId;
            $revision = '';
        }
        if (!is_string($actorId) || $actorId === '') {
            throw self::unavailable();
        }
        $vector = $this->epochs->readVector($accountId, $actorId);
        if (!is_string($vector['catalog_hash'] ?? null) || preg_match('/\A[0-9a-f]{16}\z/', $vector['catalog_hash']) !== 1
            || array_any(['rev_epoch', 'policy_epoch', 'role_epoch', 'app_seat_epoch'],
                static fn (string $key): bool => !is_int($vector[$key] ?? null) || $vector[$key] < 1)) {
            throw self::unavailable();
        }

        $fingerprint = hash('sha256', implode('|', [
            $accountId,
            $actorId,
            $identity,
            $revision,
            (string) $vector['rev_epoch'],
            (string) $vector['policy_epoch'],
            (string) $vector['role_epoch'],
            (string) $vector['app_seat_epoch'],
            $vector['catalog_hash'],
        ]));

        return [StateToken::of(
            storageId: $this->storageId,
            panel: $panel->id(),
            incarnation: $this->incarnation,
            version: $vector['policy_epoch'],
            generation: $vector['role_epoch'],
            fingerprint: $fingerprint,
            epoch: $vector['rev_epoch'],
            subjectRevision: $vector['app_seat_epoch'],
        ), $identity];
    }

    private static function unavailable(): DomainProblem
    {
        return new DomainProblem(
            category: ProblemCategory::Conflict,
            errorCode: 'access.consistency_error',
            detail: 'The current authorization state is unavailable.',
            retryable: true,
        );
    }

    /**
     * Executes `$reader` fenced by before/after `StateToken` verification (up to 3 attempts).
     *
     * @template T
     * @param callable(): T $reader
     * @return T
     */
    public function readFenced(Panel $panel, TenantRef $tenant, callable $reader, int $maxAttempts = self::MAX_FENCE_ATTEMPTS): mixed
    {
        $attempts = max(1, min($maxAttempts, self::MAX_FENCE_ATTEMPTS));

        $original = null;
        for ($attempt = 1; $attempt <= $attempts; ++$attempt) {
            [$before, $identity] = $this->capture($panel, $tenant);
            $original ??= $identity;
            if ($original !== $identity) {
                throw self::unavailable();
            }
            $result = $reader();
            [$after, $current] = $this->capture($panel, $tenant);
            if ($current !== $original) {
                throw self::unavailable();
            }
            if ($before->equals($after)) {
                return $result;
            }
        }

        throw new DomainProblem(
            category: ProblemCategory::Conflict,
            errorCode: 'access.consistency_error',
            detail: sprintf('Authority read fence changed across %d consecutive attempts.', $attempts),
            context: ['attempts' => $attempts, 'panel' => $panel->id()],
            retryable: true,
        );
    }
}
