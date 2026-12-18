<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Presentation\Wire;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Wire\Server\WireCall;
use FlexChassis\Wire\WireError;
use FlexChassis\Wire\WireResult;
use FlexCrm\Modules\DocumentVault\Infrastructure\Persistence\Repositories\PgEntityAclProjectionRepository;
use Illuminate\Database\Connection;
use Illuminate\Support\Str;

final readonly class ApplyProjectFenceHandler
{
    public function __construct(private PgEntityAclProjectionRepository $repository) {}

    public static function validate(WireCall $call): void
    {
        $body = $call->payload();
        if (count((array) $body) !== 5 || !Str::isUuid($body->projectId ?? null) || !Str::isUuid($body->resourceId ?? null)
            || ($body->operationId ?? null) !== $call->operationId || !is_int($body->nextEpoch ?? null) || $body->nextEpoch <= 0
            || !in_array($body->decision ?? null, ['archive', 'revoke', 'restrict'], true)) {
            throw new WireError('invalid_project_fence', 422, 'Invalid project fence command.');
        }
    }

    #[\NoDiscard]
    public function execute(WireCall $call, Connection $db, ScopeContext $scope): WireResult
    {
        self::validate($call);
        $body = $call->payload();
        $epoch = $this->repository->advanceProjectWriteFence(
            $db, $scope, $body->projectId, $body->resourceId, $body->nextEpoch, $body->decision,
        );

        return WireResult::applied((object) [
            'projectId' => $body->projectId, 'resourceId' => $body->resourceId,
            'appliedEpoch' => $epoch, 'operationId' => $call->operationId,
        ]);
    }
}
