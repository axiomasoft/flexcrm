<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Infrastructure\Snapshot;

use Closure;
use DateTimeImmutable;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\Entitlements\Application\AuthorityGrant;
use FlexCrm\Modules\Entitlements\Application\Snapshot\SnapshotExportService;
use FlexCrm\Modules\Entitlements\Infrastructure\Database\CentralDatabase;
use Illuminate\Database\PostgresConnection;
use Tariffler\Core\Catalog\SetOverride;
use Tariffler\Core\Data\AdminProof;
use Tariffler\Core\Data\CatalogResult;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Enums\OverrideAction;

final readonly class AccountOverrideService
{
    public function __construct(
        private CentralDatabase $database,
        private SnapshotAuthorityGrants $grants,
        private SnapshotExportService $snapshots,
        private SetOverride $overrides,
    ) {}

    public function set(
        string $account, string $key, string $feature, OverrideAction $action, DateTimeImmutable $from, ?DateTimeImmutable $until,
        int $revision, string $operation, AdminProof $proof, Ref $authority, Ref $evidence, ?string $assignment = null, ?array $value = null,
    ): CatalogResult {
        return $this->change($account, $key, $operation, fn (AuthorityGrant $grant, Ref $subject): CatalogResult => $this->overrides->override(
            $grant->spaceId, $key, $subject, $feature, $action, $from, $until, $revision, $operation, $proof, $authority, $evidence,
            assignmentId: $assignment, value: $value,
        ));
    }

    public function revoke(
        string $account, string $key, DateTimeImmutable $from, ?DateTimeImmutable $until, int $revision,
        string $operation, AdminProof $proof, string $reason, Ref $evidence,
    ): CatalogResult {
        return $this->change($account, $key, $operation, fn (AuthorityGrant $grant): CatalogResult => $this->overrides->revoke(
            $grant->spaceId, $key, $from, $until, $revision, $operation, $proof, $reason, $evidence,
        ));
    }

    private function change(string $account, string $key, string $operation, Closure $apply): CatalogResult
    {
        $db = $this->database->verified();
        if ($db->getConfig('username') !== 'cp_worker' || $db->transactionLevel() !== 0) {
            throw new WireError('entitlement_unverifiable', 403, 'Account overrides require the control-plane worker.');
        }
        $grant = $this->grants->forAccount($db, $account, $operation);
        $subject = new Ref('flexcrm', 'account', $account);

        return $this->snapshots->mutate($grant, function (PostgresConnection $db, Closure $write) use ($grant, $subject, $key, $apply): CatalogResult {
            $otherAccount = $db->table('entitlements.trf_overrides')->useWritePdo()->where('space_id', $grant->spaceId)
                ->where('override_key', Ref::normalizeId($key))->whereRaw('target_key <> (?::jsonb)::text', [$subject->key()])->exists();
            if ($otherAccount) {
                throw new WireError('entitlement_unverifiable', 403, 'The override key belongs to another target.');
            }
            $result = $apply($grant, $subject);
            if ($result->resultRef !== null) {
                $write();
            }

            return $result;
        });
    }
}
