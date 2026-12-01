<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter;

use FlexChassis\Kernel\Scope\SchemaSearchPath;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Kernel\Scope\TenantBindingExpectation;
use FlexChassis\Runtime\QueueRegistry;
use Illuminate\Database\Connection;
use Illuminate\Support\Str;
use LogicException;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Drive\Actions\Drives\PurgeDriveStepAction;
use Vaulter\Exceptions\Database\ConcurrentUpdateException;

final readonly class PurgeDriveWorker
{
    public const string TYPE = 'files.vaulter.purge_drive';

    public function __construct(
        private VaulterDatabase $database,
        private OfficeFilesTransactionContext $transaction,
        private PurgeDriveStepAction $step,
        private QueueRegistry $queue,
    ) {}

    /** @return array<string, string|null> */
    public static function payload(ScopeContext $scope, int|string $drive, int|string|null $tenant): array
    {
        $scope = OfficeFilesTransactionContext::forCompany($scope);
        $binding = $scope->binding;
        if ($binding === null || $scope->scopeMode->isSystem() || !is_string($tenant) || $tenant !== $scope->scopeId) {
            throw new LogicException('Drive purge requires the tenant of the verified Files operation.');
        }

        return [
            'drive' => self::uuid($drive),
            'tenant' => self::uuid($tenant),
            'account' => $scope->accountId,
            'incarnation' => $scope->incarnation,
            'resource' => $binding->resourceRef,
            'generation' => $binding->recoveryGeneration,
            'protocol' => $binding->protocol,
            'owner' => $binding->ownerId,
        ];
    }

    /** @param array<string, bool|int|string|null> $payload Verified by QueueRegistry. */
    public function handle(array $payload): void
    {
        $drive = self::uuid($payload['drive'] ?? null);
        $tenant = self::uuid($payload['tenant'] ?? null);
        $incarnation = self::required($payload['incarnation'] ?? null);
        $scope = new ScopeContext(
            gucPrefix: 'flexcrm',
            accountId: self::required($payload['account'] ?? null),
            incarnation: $incarnation,
            scopeId: $tenant,
            scopeMode: ScopeMode::Scoped,
            visibleScopeIds: [$tenant],
            actorId: null,
            activeRoleId: null,
            searchPath: SchemaSearchPath::from(['files', 'ext']),
            scopeGucNoun: 'company',
            binding: new TenantBindingExpectation(
                self::required($payload['resource'] ?? null),
                $incarnation,
                ($payload['generation'] ?? null) === null ? null : self::required($payload['generation']),
                self::required($payload['protocol'] ?? null),
                self::required($payload['owner'] ?? null),
            ),
        );
        $db = $this->database->connection();
        if ($db->getDriverName() !== 'pgsql' || $db->getConfig('username') !== 'office_files_worker'
            || $db->transactionLevel() !== 0) {
            throw new LogicException('Drive purge requires an idle PostgreSQL Files worker connection.');
        }

        // The binding CTE sets company, visible companies and Vaulter tenant together before
        // Vaulter's first drive lookup. They remain local to this bounded purge step.
        $complete = $this->transaction->run($db, $scope, function (Connection $db) use ($drive, $tenant): bool {
            $locked = $db->table('files.v_drives')->where('tenant_id', $tenant)->where('id', $drive)
                ->orderBy('id')->lockForUpdate()->first(['id', 'status']);
            if ($locked?->status === 'deleting'
                && $db->scalar('SELECT pg_catalog.pg_try_advisory_xact_lock(pg_catalog.hashtextextended(?, 0))',
                    ['vaulter:drives:'.$drive], false) !== true) {
                throw new ConcurrentUpdateException();
            }

            return $this->database->write(fn (): bool => $this->step->execute($drive, $tenant));
        });
        if (!$complete) {
            $this->queue->dispatch(self::TYPE, $payload);
        }
    }

    private static function uuid(mixed $value): string
    {
        if (!is_string($value) || !Str::isUuid($value) || $value !== strtolower($value)) {
            throw new LogicException('Drive purge requires trusted drive and tenant UUIDs.');
        }

        return $value;
    }

    private static function required(mixed $value): string
    {
        if (!is_string($value) || $value === '') {
            throw new LogicException('Drive purge requires a complete tenant binding.');
        }

        return $value;
    }
}
