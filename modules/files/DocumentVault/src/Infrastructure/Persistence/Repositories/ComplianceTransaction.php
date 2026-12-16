<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Persistence\Repositories;

use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use LogicException;

final readonly class ComplianceTransaction
{
    public function __construct(private DatabaseManager $database) {}

    /**
     * @template T
     * @param callable(Connection): T $work
     * @return T
     */
    public function run(string $accountId, string $companyId, callable $work, ?string $actorId = null): mixed
    {
        return $this->database->connection('pgsql')->transaction(
            static function (Connection $tx) use ($accountId, $companyId, $actorId, $work) {
                self::bind($tx, $accountId, $companyId, $actorId);

                return $work($tx);
            }
        );
    }

    public static function bind(Connection $tx, string $accountId, string $companyId, ?string $actorId = null): void
    {
        if ($tx->transactionLevel() < 1) {
            throw new LogicException('A transaction is required for the company scope.');
        }
        $tx->selectOne(
            <<<'SQL'
            SELECT pg_catalog.set_config('flexcrm.account_id', ?, true),
                   pg_catalog.set_config('flexcrm.company_id', ?, true),
                   pg_catalog.set_config('flexcrm.company_mode', 'company', true),
                   pg_catalog.set_config('flexcrm.visible_company_ids', ?, true),
                   pg_catalog.set_config('flexcrm.actor_id', ?, true),
                   pg_catalog.set_config('vaulter.tenant_id', ?, true)
            SQL,
            [$accountId, $companyId, '{'.$companyId.'}', $actorId ?? '', $companyId],
            false,
        );
    }
}
