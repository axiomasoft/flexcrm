<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Infrastructure\Erasure;

use Closure;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Runtime\FileSecrets;
use FlexChassis\Wire\Signing\WireContext;
use FlexCrm\Modules\Audit\Application\Erasure\ErasureCellReceipt;
use FlexCrm\Modules\Audit\Application\Erasure\Ports\ErasureParticipants;
use FlexCrm\Modules\Audit\Infrastructure\Erasure\Repositories\PgErasureInventory;
use FlexCrm\Modules\Feed\Domain\Contracts\FeedSubjectErasure;

final readonly class CommsErasureParticipants implements ErasureParticipants
{
    /**
     * @param Closure(ScopeContext, string): WireContext $identity
     * @param Closure(): void $probeDependencies
     */
    public function __construct(
        private PgErasureInventory $inventory,
        private FeedSubjectErasure $feedErasure,
        private WireErasureMessenger $messenger,
        private WireErasureFiles $files,
        private WireKnowKitSubjectPurge $knowKit,
        private FileSecrets $secrets,
        private Closure $identity,
        private Closure $probeDependencies,
    ) {}

    public function preflight(ScopeContext $scope): array
    {
        $domains = $this->inventory->verify($scope);
        ($this->identity)($scope, 'messenger');
        ($this->identity)($scope, 'files');
        ($this->identity)($scope, 'ai');
        $this->secrets->key('erasure-subject-salt.json', 32);
        $this->secrets->key('erasure-signing.json', 64, maximumBytes: 64);
        ($this->probeDependencies)();

        return $domains;
    }

    public function messenger(ScopeContext $scope, array $job): ErasureCellReceipt
    {
        return $this->messenger->reconcile(($this->identity)($scope, 'messenger'), $job);
    }

    public function files(ScopeContext $scope, array $job): ErasureCellReceipt
    {
        return $this->files->reconcile(($this->identity)($scope, 'files'), $job);
    }

    public function feed(ScopeContext $scope, array $job, int $batchSize): ?array
    {
        return $this->feedErasure->purgeBatch(
            $scope,
            (string) $job['id'],
            (string) $job['subject_id'],
            (string) $job['subject_type'],
            (string) $job['erasure_mode'],
            (string) $job['lease_token'],
            $job['held_artifacts'] ?? [],
            $job['checkpoint'] ?? [],
            $batchSize,
        );
    }

    public function knowKit(ScopeContext $scope, array $job): ErasureCellReceipt
    {
        ['key' => $salt] = $this->secrets->key('erasure-subject-salt.json', 32);

        return $this->knowKit->purge(($this->identity)($scope, 'ai'), $job['id'], $job['id'],
            hash_hmac('sha256', $job['subject_id'], $salt), []);
    }
}
