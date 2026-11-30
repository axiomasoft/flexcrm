<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Infrastructure\Snapshot;

use FlexChassis\Wire\WireError;
use FlexCrm\Modules\Entitlements\Application\AuthorityGrant;
use FlexCrm\Modules\Entitlements\Infrastructure\Database\CentralDatabase;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\PostgresConnection;
use Tariffler\Core\Access\AuthorityHeads;
use Tariffler\Core\Access\DecideAccess;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Enums\AuthorityHeadKind;
use Tariffler\Core\Storage\CommandJournal;

final readonly class SnapshotAuthorityGrants
{
    public function __construct(private CentralDatabase $database, private Repository $config) {}

    public function forProvisioning(string $operation, string $account): AuthorityGrant
    {
        $db = $this->database->verified();
        if ($db->getConfig('username') !== 'cp_worker'
            || !$db->table('provisioning.cp_provisioning_sagas')->useWritePdo()
                ->where('operation_id', $operation)->where('account_id', $account)
                ->whereIn('state', ['RECEIVED', 'QUOTA_RESERVED', 'POST_CLONE_HARDENED'])->exists()) {
            throw new WireError('entitlement_unverifiable', 403, 'The provisioning intent does not authorize a snapshot.');
        }

        return $this->forAccount($db, $account, $operation);
    }

    /** Call only after the host has admitted the exact account operation. */
    public function forAccount(PostgresConnection $db, string $account, string $operation): AuthorityGrant
    {
        $space = (string) $this->config->get('tariffler.space_id');
        $authority = new Ref('flexcrm', 'authority', 'global_identity');
        $stream = new Ref('flexcrm', 'account', $account);
        // Snapshot policy is account-wide. A tenant actor's own grants must not shape the shared snapshot.
        $service = new Ref('flexcrm', 'service', 'provisioning');
        $subject = AuthorityHeads::query($db, $space, $authority, $stream, AuthorityHeadKind::Subject, $service->key())->first();
        $head = AuthorityHeads::query($db, $space, $authority, $stream, AuthorityHeadKind::Stream, '*')->first();
        $sequence = min((int) ($subject->observed_through ?? 0), (int) ($head->observed_through ?? 0));
        if ($sequence < 1 || $subject->blocked || $head->blocked || $subject->stream_gap || $head->stream_gap) {
            throw new WireError('entitlement_unverifiable', 403, 'The account entitlement authority is unavailable.');
        }
        $now = CommandJournal::now($db);

        return new AuthorityGrant(
            $space, $account, 'service', 'provisioning', DecideAccess::ACTION, null, null,
            (int) $subject->epoch, $sequence, $now, $now->modify('+50 seconds'), hash('sha256', $account."\n".$operation),
        );
    }
}
