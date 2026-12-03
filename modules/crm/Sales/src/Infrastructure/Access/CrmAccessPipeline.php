<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Infrastructure\Access;

use Closure;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\Access\Contracts\AccessPipeline;
use FlexCrm\Modules\Access\Contracts\PreparedAuthorization;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Sales\Domain\Problems\SalesProblems;

final readonly class CrmAccessPipeline implements AccessPipeline
{
    public function __construct(private AccessPipeline $access) {}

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

    private static function problem(WireError $error): DomainProblem
    {
        return SalesProblems::fromCode($error->errorCode, $error->httpStatus(), $error->getMessage(), $error->isRetryable());
    }
}
