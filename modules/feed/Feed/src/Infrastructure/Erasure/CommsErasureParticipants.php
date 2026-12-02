<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Infrastructure\Erasure;

use Closure;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Runtime\FileSecrets;
use FlexChassis\Wire\Signing\WireContext;
use FlexCrm\Modules\Messenger\Application\Erasure\ErasureCellReceipt;
use FlexCrm\Modules\Messenger\Application\Erasure\Ports\ErasureParticipants;
use FlexCrm\Modules\Messenger\Infrastructure\Erasure\Repositories\{PgErasureContent, PgErasureInventory};
use FlexCrm\Modules\Notifications\Application\Ports\RealtimeSessions;
use FlexCrm\Modules\Notifications\Contracts\RealtimePublisherPort;

final readonly class CommsErasureParticipants implements ErasureParticipants
{
    /**
     * @param Closure(ScopeContext, string): WireContext $identity
     * @param Closure(): void $probeDependencies
     */
    public function __construct(
        private PgErasureInventory $inventory,
        private PgErasureContent $local,
        private RealtimeSessions $sessions,
        private RealtimePublisherPort $realtime,
        private WireErasureFiles $files,
        private WireKnowKitSubjectPurge $knowKit,
        private FileSecrets $secrets,
        private Closure $identity,
        private Closure $probeDependencies,
    ) {}

    public function preflight(ScopeContext $scope): array
    {
        $spaces = $this->inventory->verify($scope);
        ($this->identity)($scope, 'files');
        ($this->identity)($scope, 'ai');
        $this->secrets->key('erasure-subject-salt.json', 32);
        $this->secrets->key('erasure-signing.json', 64, maximumBytes: 64);
        ($this->probeDependencies)();

        return $spaces;
    }

    public function terminateSessions(ScopeContext $scope, array $job): void
    {
        foreach ($this->sessions->revoke($scope->accountId, $job['subject_id'], $job['id']) as $key) {
            $this->realtime->terminate($key);
        }
    }

    public function files(ScopeContext $scope, array $job): ErasureCellReceipt
    {
        return $this->files->reconcile(($this->identity)($scope, 'files'), $job);
    }

    public function content(ScopeContext $scope, array $job, int $batchSize): ?array
    {
        return $this->local->content($scope, $job, $batchSize);
    }

    public function derived(ScopeContext $scope, array $job, int $batchSize): ?array
    {
        return $this->local->derived($scope, $job, $batchSize);
    }

    public function knowKit(ScopeContext $scope, array $job): ErasureCellReceipt
    {
        ['key' => $salt] = $this->secrets->key('erasure-subject-salt.json', 32);

        return $this->knowKit->purge(($this->identity)($scope, 'ai'), $job['id'], $job['id'],
            hash_hmac('sha256', $job['subject_id'], $salt), []);
    }
}
