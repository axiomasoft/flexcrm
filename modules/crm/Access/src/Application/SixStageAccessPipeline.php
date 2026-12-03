<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Application;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Access\Domain\Problems\AccessControlProblems;
use Closure;
use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexCrm\Modules\Access\Application\Ports\EpochFenceRevalidator;
use FlexCrm\Modules\Access\Contracts\AccessPipeline;
use FlexCrm\Modules\Access\Contracts\FieldPolicyEnforcer;
use FlexCrm\Modules\Access\Contracts\PreparedAuthorization;
use InvalidArgumentException;
use PDO;

final readonly class SixStageAccessPipeline implements AccessPipeline
{
    public function __construct(
        private Closure $connection,
        private Closure $authorize,
        private FieldPolicyEnforcer $fields,
        private ScopedDatabasePort $database,
        private EpochFenceRevalidator $fence,
    ) {}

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
        $db = ($this->connection)();
        self::assertOutsideTransaction($db);
        if ($collection && $input !== null) {
            throw new InvalidArgumentException('A collection authorization cannot authorize a mutation.');
        }
        try {
            $result = ($this->authorize)($db, $permission, $fields, $feature, $input !== null, $resource, $narrowing, $collection);
            if ($input !== null) {
                $this->fields->assertWrite($result->fields, $input);
            }
            $this->fields->assertQuery($result->fields, $query);

            return $result;
        } finally {
            self::assertOutsideTransaction($db);
        }
    }

    /** @param Closure(object): mixed $work */
    public function execute(PreparedAuthorization $authorization, Closure $work): mixed
    {
        return $this->database->run(function () use ($authorization, $work): mixed {
            $db = ($this->connection)();
            $this->fence->revalidate($authorization, $db);

            return $work($db);
        });
    }

    public static function assertOutsideTransaction(object $db): void
    {
        $pdo = $db->getRawPdo();
        if ($db->transactionLevel() !== 0 || ($pdo instanceof PDO && $pdo->inTransaction())) {
            throw AccessControlProblems::authorityInOpenTransaction('Authority entry requires transaction level zero.');
        }
    }
}
