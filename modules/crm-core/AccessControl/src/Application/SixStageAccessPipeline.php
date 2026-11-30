<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AccessControl\Application;

use Closure;
use FlexCrm\Modules\AccessControl\Contracts\AccessPipelinePort;
use FlexCrm\Modules\AccessControl\Contracts\FieldPolicyEnforcerPort;
use FlexCrm\Modules\AccessControl\Contracts\PreparedAuthorization;
use FlexCrm\Modules\OrgStructure\Application\Ports\OrgTransactionPort;
use Illuminate\Database\ConnectionInterface;
use InvalidArgumentException;
use LogicException;
use PDO;

final readonly class SixStageAccessPipeline implements AccessPipelinePort
{
    public function __construct(
        private Closure $connection,
        private Closure $authorize,
        private FieldPolicyEnforcerPort $fields,
        private OrgTransactionPort $transactions,
        private Tx1EpochFenceRevalidator $fence,
    ) {}

    public function prepare(string $permission, array $fields, ?string $feature = null, ?array $input = null,
        array $query = [], ?array $resource = null, array $narrowing = [], bool $collection = false): PreparedAuthorization
    {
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

    /** @param Closure(ConnectionInterface): mixed $work */
    public function execute(PreparedAuthorization $authorization, Closure $work): mixed
    {
        return $this->transactions->run(function () use ($authorization, $work): mixed {
            $db = ($this->connection)();
            $this->fence->revalidate($authorization, $db);

            return $work($db);
        });
    }

    public static function assertOutsideTransaction(ConnectionInterface $db): void
    {
        $pdo = $db->getRawPdo();
        if ($db->transactionLevel() !== 0 || ($pdo instanceof PDO && $pdo->inTransaction())) {
            throw new AuthorityInOpenTransactionException('Authority entry requires transaction level zero.');
        }
    }
}

final class AuthorityInOpenTransactionException extends LogicException {}
