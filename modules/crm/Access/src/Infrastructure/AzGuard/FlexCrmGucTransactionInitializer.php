<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Infrastructure\AzGuard;

use AzGuard\Contracts\Storage\TransactionContextInitializer;
use Closure;
use FlexChassis\Kernel\Database\TenantBindingMismatchException;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use Illuminate\Database\ConnectionInterface;
use PDO;

/**
 * Live `AzGuard\Contracts\Storage\TransactionContextInitializer` (`S08`, `S09`, `S11`).
 *
 * Inside an already-opened `Tx1` transaction, in **1 RTT**:
 * 1. Verifies `public.tenant_binding` (singleton, protocol, PG 19, database & session user).
 * 2. Sets ALL canonical `flexcrm.*` GUCs strictly transaction-local via `pg_catalog.set_config(..., true)`:
 *    `account_id`, `active_company_id` (+ `company_id`), `company_mode`, `visible_company_ids`,
 *    `actor_user_id` (+ `actor_id`), `active_role_id`, `org_scope_ltree`, `licensed_slots`,
 *    `read_verticals`, `write_verticals`.
 *
 * Strictly forbids session-level `SET` and advisory locks (`S08`, `S09`).
 *
 * @phpstan-type GucPayload array{
 *     account_id: string,
 *     active_company_id: string,
 *     company_mode: string,
 *     visible_company_ids: list<string>,
 *     actor_user_id: string,
 *     active_role_id: string,
 *     org_scope_ltree: string,
 *     licensed_slots: list<string>,
 *     read_verticals: list<string>,
 *     write_verticals: list<string>,
 *     expected_resource_ref?: ?string,
 *     expected_incarnation?: ?string,
 *     expected_recovery_generation?: ?string
 * }
 */
final readonly class FlexCrmGucTransactionInitializer implements TransactionContextInitializer
{
    /** @var list<string> */
    public const array CANONICAL_GUCS = [
        'flexcrm.account_id',
        'flexcrm.active_company_id',
        'flexcrm.company_id',
        'flexcrm.company_mode',
        'flexcrm.visible_company_ids',
        'flexcrm.actor_user_id',
        'flexcrm.actor_id',
        'flexcrm.active_role_id',
        'flexcrm.org_scope_ltree',
        'flexcrm.licensed_slots',
        'flexcrm.read_verticals',
        'flexcrm.write_verticals',
    ];

    private const string UUID_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i';

    /** @var list<string> */
    private const array ALLOWED_COMPANY_MODES = [
        'single',
        'holding_subtree',
        'holding_all',
        'holding',
        'subtree',
        'system',
    ];

    /**
     * @param Closure(): GucPayload $payloadResolver
     */
    public function __construct(
        private Closure $payloadResolver,
    ) {}

    public function initialize(ConnectionInterface $connection, ?string $panel = null): void
    {
        if ($panel !== null && $panel !== 'crm') {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'access.panel_mismatch',
                detail: sprintf('FlexCrmGucTransactionInitializer does not accept panel "%s".', $panel),
            );
        }

        if ($connection->getDriverName() !== 'pgsql') {
            throw new TenantBindingMismatchException('Transaction GUC initialization requires PostgreSQL 19.');
        }

        $pdo = method_exists($connection, 'getPdo') ? $connection->getPdo() : null;
        if ($connection->transactionLevel() === 0 && (!$pdo instanceof PDO || !$pdo->inTransaction())) {
            throw new TenantBindingMismatchException('Transaction GUC initialization requires an open database transaction (Tx1).');
        }

        $payload = ($this->payloadResolver)();
        [$expectedResourceRef, $expectedIncarnation, $expectedRecoveryGeneration] = $this->assertValidPayload($payload);

        $visiblePgArray = $payload['visible_company_ids'] === []
            ? '{}'
            : '{'.implode(',', $payload['visible_company_ids']).'}';
        $licensedCsv = implode(',', $payload['licensed_slots']);
        $readVerticalsCsv = implode(',', $payload['read_verticals']);
        $writeVerticalsCsv = implode(',', $payload['write_verticals']);

        $row = $connection->selectOne(<<<'SQL'
            WITH binding AS MATERIALIZED (
                SELECT 1 AS ok
                  FROM public.tenant_binding b
                 WHERE b.singleton = true
                   AND b.owner_id = 'tenant-postgres'
                   AND b.protocol IN ('tenant.binding/1', 'tenant-postgres/v1')
                   AND b.resource_ref = ?
                   AND b.incarnation = ?
                   AND b.recovery_generation = ?
                   AND pg_catalog.current_setting('server_version_num')::integer / 10000 = 19
                   AND current_user = session_user
            )
            SELECT
                binding.ok AS verified,
                pg_catalog.set_config('flexcrm.account_id', ?, true) AS account_id,
                pg_catalog.set_config('flexcrm.active_company_id', ?, true) AS active_company_id,
                pg_catalog.set_config('flexcrm.company_id', ?, true) AS company_id,
                pg_catalog.set_config('flexcrm.company_mode', ?, true) AS company_mode,
                pg_catalog.set_config('flexcrm.visible_company_ids', ?, true) AS visible_company_ids,
                pg_catalog.set_config('flexcrm.actor_user_id', ?, true) AS actor_user_id,
                pg_catalog.set_config('flexcrm.actor_id', ?, true) AS actor_id,
                pg_catalog.set_config('flexcrm.active_role_id', ?, true) AS active_role_id,
                pg_catalog.set_config('flexcrm.org_scope_ltree', ?, true) AS org_scope_ltree,
                pg_catalog.set_config('flexcrm.licensed_slots', ?, true) AS licensed_slots,
                pg_catalog.set_config('flexcrm.read_verticals', ?, true) AS read_verticals,
                pg_catalog.set_config('flexcrm.write_verticals', ?, true) AS write_verticals
              FROM binding
            SQL, [
            $expectedResourceRef,
            $expectedIncarnation,
            $expectedRecoveryGeneration,
            $payload['account_id'],
            $payload['active_company_id'],
            $payload['active_company_id'],
            $payload['company_mode'],
            $visiblePgArray,
            $payload['actor_user_id'],
            $payload['actor_user_id'],
            $payload['active_role_id'],
            $payload['org_scope_ltree'],
            $licensedCsv,
            $readVerticalsCsv,
            $writeVerticalsCsv,
        ], false);

        if ($row === null || (int) ($row->verified ?? 0) !== 1) {
            throw new TenantBindingMismatchException('Tenant binding verification failed during Tx1 GUC initialization.');
        }
    }

    /**
     * @param GucPayload $payload
     * @return array{0: string, 1: string, 2: string}
     */
    private function assertValidPayload(array $payload): array
    {
        if ($payload['account_id'] === '' || $payload['active_company_id'] === '' || $payload['actor_user_id'] === '') {
            throw new TenantBindingMismatchException('Missing required account_id, active_company_id, or actor_user_id for Tx1 GUC binding.');
        }

        if (!in_array($payload['company_mode'], self::ALLOWED_COMPANY_MODES, true)) {
            throw new TenantBindingMismatchException(sprintf('Unsupported company_mode "%s".', $payload['company_mode']));
        }

        foreach ($payload['visible_company_ids'] as $companyId) {
            if (!is_string($companyId) || preg_match(self::UUID_PATTERN, $companyId) !== 1) {
                throw new TenantBindingMismatchException('Invalid UUID in visible_company_ids for Tx1 GUC binding.');
            }
        }

        $expectedResourceRef = array_key_exists('expected_resource_ref', $payload) && $payload['expected_resource_ref'] !== null
            ? $payload['expected_resource_ref']
            : 'account:'.$payload['account_id'];
        $expectedIncarnation = $payload['expected_incarnation'] ?? null;
        $expectedRecoveryGeneration = $payload['expected_recovery_generation'] ?? null;

        if (!is_string($expectedResourceRef) || $expectedResourceRef === ''
            || !is_string($expectedIncarnation) || $expectedIncarnation === ''
            || !is_string($expectedRecoveryGeneration) || $expectedRecoveryGeneration === '') {
            throw new TenantBindingMismatchException('Missing required tenant binding expectations (resource_ref, incarnation, recovery_generation).');
        }

        return [$expectedResourceRef, $expectedIncarnation, $expectedRecoveryGeneration];
    }
}
