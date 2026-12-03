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
     * @param ?Closure(): ?string $actorIdResolver
     */
    public function __construct(
        private EpochFenceRepository $epochs,
        private ?Closure $actorIdResolver = null,
        private string $storageId = 'default',
        private string $incarnation = 'flexcrm-v1',
    ) {}

    public function id(): string
    {
        return self::SOURCE_ID;
    }

    public function state(Panel $panel, TenantRef $tenant): StateToken
    {
        $accountId = $tenant->id();
        $actorId = $this->actorIdResolver !== null ? ($this->actorIdResolver)() : null;

        if ($accountId === null || $accountId === '' || $actorId === null || $actorId === '') {
            return StateToken::of(
                storageId: $this->storageId,
                panel: $panel->id(),
                incarnation: $this->incarnation,
                version: 0,
                generation: 0,
                fingerprint: hash('sha256', 'unscoped'),
                epoch: 0,
                subjectRevision: 0,
            );
        }

        $vector = $this->epochs->readVector($accountId, $actorId);
        if ($vector === null) {
            return StateToken::of(
                storageId: $this->storageId,
                panel: $panel->id(),
                incarnation: $this->incarnation,
                version: 0,
                generation: 0,
                fingerprint: hash('sha256', 'missing:'.$accountId.':'.$actorId),
                epoch: 0,
                subjectRevision: 0,
            );
        }

        $fingerprint = hash('sha256', implode('|', [
            $accountId,
            $actorId,
            (string) $vector['rev_epoch'],
            (string) $vector['policy_epoch'],
            (string) $vector['role_epoch'],
            (string) $vector['app_seat_epoch'],
            $vector['catalog_hash'],
        ]));

        return StateToken::of(
            storageId: $this->storageId,
            panel: $panel->id(),
            incarnation: $this->incarnation,
            version: $vector['policy_epoch'],
            generation: $vector['role_epoch'],
            fingerprint: $fingerprint,
            epoch: $vector['rev_epoch'],
            subjectRevision: $vector['app_seat_epoch'],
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

        for ($attempt = 1; $attempt <= $attempts; ++$attempt) {
            $before = $this->state($panel, $tenant);
            $result = $reader();
            $after = $this->state($panel, $tenant);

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
