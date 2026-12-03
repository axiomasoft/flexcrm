<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Infrastructure\Access;

use Closure;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\Access\Contracts\AccessPipelinePort;
use FlexCrm\Modules\Access\Contracts\PreparedAuthorization;
use FlexCrm\Modules\Sales\Contracts\CrmProblem;

final readonly class CrmAccessPipeline implements AccessPipelinePort
{
    public function __construct(private AccessPipelinePort $access) {}

    public function prepare(
        string $permission,
        array $fields,
        ?string $feature = null,
        ?array $input = null,
        array $query = [],
        ?array $resource = null,
        array $narrowing = [],
        bool $collection = false,
    ): PreparedAuthorization {
        try {
            return $this->access->prepare($permission, $fields, $feature, $input, $query, $resource, $narrowing, $collection);
        } catch (WireError $error) {
            throw self::problem($error);
        }
    }

    public function execute(PreparedAuthorization $authorization, Closure $work): mixed
    {
        try {
            return $this->access->execute($authorization, $work);
        } catch (WireError $error) {
            throw self::problem($error);
        }
    }

    private static function problem(WireError $error): CrmProblem
    {
        return new CrmProblem($error->errorCode, $error->status, $error->getMessage(), $error->retryable);
    }
}
