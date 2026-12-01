<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OfficeCollab\Infrastructure\Vaulter;

use FlexCrm\Modules\OfficeCollab\Application\Revocation\Services\FourVectorPermissionVersionService;
use FlexCrm\Modules\OfficeCollab\Domain\Revocation\PermissionChanged;
use FlexCrm\Modules\OfficeCollab\Domain\Revocation\PermissionScope;
use Illuminate\Database\Connection;
use JsonException;
use RuntimeException;

final readonly class CollaborationTariffRevocations
{
    public const string CHANNEL = 'entitlements.policy_epoch.bumped';

    public function __construct(private CollaborationTariffPolicy $policy, private FourVectorPermissionVersionService $versions) {}

    public function onPolicyEpoch(Connection $db, string $payload): void
    {
        try {
            $event = json_decode($payload, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return;
        }

        $account = $event['account_id'] ?? null;
        if (PermissionScope::isUuid($account)) {
            $this->revokeIfBlocked($db, $account);
        }
    }

    public function reconcile(Connection $db): void
    {
        foreach ($db->select('SELECT files.collab_tariff_accounts() AS account_id', [], false) as $row) {
            $this->revokeIfBlocked($db, $row->account_id);
        }
    }

    private function revokeIfBlocked(Connection $db, string $account): void
    {
        if ($db->transactionLevel() !== 0) {
            throw new RuntimeException('Tariff reconciliation requires an idle Files connection.');
        }
        $decision = $this->policy->current($account);
        if ($decision === null || $decision['allowed']) {
            return;
        }

        $changed = $db->transaction(static fn (Connection $tx): array => $tx->select(
            'SELECT * FROM files.collab_apply_tariff_epoch(?::uuid, ?::bigint)', [$account, $decision['epoch']], false,
        ));
        $this->versions->deliverCommitted($db, array_map(static fn (object $row): PermissionChanged => new PermissionChanged(
            $row->company_id, PermissionScope::forVector('global'), (int) $row->permission_version,
        ), $changed));
    }
}
