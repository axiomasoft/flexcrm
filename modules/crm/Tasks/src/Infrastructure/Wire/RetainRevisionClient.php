<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Infrastructure\Wire;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Wire\Client\WireDeadlineBudget;
use FlexChassis\Wire\{WireError, WireOperation};
use FlexCrm\Modules\Access\Contracts\PreparedAuthorization;
use FlexCrm\Sdk\Operations\OperationContext;

final readonly class RetainRevisionClient
{
    public const string PATH = '/internal/v1/files/revisions/retain';

    public function __construct(private ResolveFilesPointerClient $files) {}

    public function retain(ScopeContext $scope, PreparedAuthorization $grant, OperationContext $ctx, array $reference,
        string $operationId, string $key, WireDeadlineBudget $budget): void
    {
        $data = $this->files->call(new WireOperation('files.revisions.retain', 'POST', self::PATH),
            $scope, $grant, $ctx, $operationId, $key, [
                'nodeId' => $reference['nodeId'], 'revisionId' => $reference['revisionId'],
                'purpose' => 'task_result', 'operationId' => $operationId,
            ], $budget);
        if (count($data) !== 5 || ($data['nodeId'] ?? null) !== $reference['nodeId'] || ($data['revisionId'] ?? null) !== $reference['revisionId']
            || ($data['operationId'] ?? null) !== $operationId || ($data['retention'] ?? null) !== 'keep_forever'
            || !UuidV7::isValid($data['receiptRef'] ?? null)) {
            throw new WireError('retention_mismatch', 503, 'Files retention receipt is unavailable.', true);
        }
    }
}
