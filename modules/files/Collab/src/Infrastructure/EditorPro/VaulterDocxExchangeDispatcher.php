<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Collab\Infrastructure\EditorPro;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\Collab\Application\Exchange\Actions\QueueDocxExchangeAction as LegacyQueueDocxExchangeAction;
use FlexCrm\Modules\Collab\Domain\Exchange\DocxExchangeDispatcher;
use FlexCrm\Modules\Collab\Domain\Exchange\DocxExchangeJobs;
use FlexCrm\Modules\Collab\Domain\Exchange\DocxJob;
use FlexCrm\Modules\Collab\Domain\Exchange\UnsafeDocx;
use FlexCrm\Modules\Collab\Domain\Problems\CollabProblems;
use FlexCrm\Modules\DocumentVault\Domain\Upload\UploadRefusal;
use Illuminate\Contracts\Auth\Access\Authorizable;

final readonly class VaulterDocxExchangeDispatcher implements DocxExchangeDispatcher
{
    public function __construct(
        private LegacyQueueDocxExchangeAction $queue,
        private DocxExchangeJobs $jobs,
    ) {}

    public function queue(ScopeContext $scope, object $actor, string $nodeId, string $idempotencyKey, ?string $docxBytes): DocxJob
    {
        try {
            return $this->queue->execute($scope, self::authorizable($actor), $nodeId, $idempotencyKey, $docxBytes);
        } catch (UnsafeDocx $failure) {
            throw CollabProblems::validation($failure->getMessage());
        } catch (UploadRefusal $failure) {
            throw CollabProblems::fromCode($failure->problem, $failure->status, $failure->retryable);
        }
    }

    public function status(ScopeContext $scope, object $actor, string $nodeId, string $jobId): DocxJob
    {
        return $this->jobs->status($scope, self::authorizable($actor), $nodeId, $jobId);
    }

    private static function authorizable(object $actor): Authorizable
    {
        if (!$actor instanceof Authorizable) {
            throw CollabProblems::fromCode('files_scope_required', 403, detail: 'Files request scope is required.');
        }

        return $actor;
    }
}
