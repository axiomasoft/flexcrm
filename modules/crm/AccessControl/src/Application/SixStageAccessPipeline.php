<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AccessControl\Application;

use Closure;
use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexCrm\Modules\AccessControl\Application\Ports\EpochFenceRevalidatorPort;
use FlexCrm\Modules\AccessControl\Contracts\AccessPipelinePort;
use FlexCrm\Modules\AccessControl\Contracts\FieldPolicyEnforcerPort;
use FlexCrm\Modules\AccessControl\Contracts\PreparedAuthorization;
use InvalidArgumentException;
use PDO;

final readonly class SixStageAccessPipeline implements AccessPipelinePort
{
    public function __construct(
        private Closure $connection,
        private Closure $authorize,
        private FieldPolicyEnforcerPort $fields,
        private ScopedDatabasePort $database,
        private EpochFenceRevalidatorPort $fence,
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
            throw new AuthorityInOpenTransactionException('Authority entry requires transaction level zero.');
        }
    }
}
