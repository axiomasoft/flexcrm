<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Infrastructure\Repositories;

use FlexCrm\Modules\Entitlements\Infrastructure\Snapshot\TarifflerAssignmentCommands;
use DateTimeImmutable;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\Entitlements\Application\AuthorityGrant;
use FlexCrm\Modules\Entitlements\Application\Ports\VerticalSlotRepositoryPort;
use FlexCrm\Modules\Entitlements\Application\Snapshot\SnapshotWireIdentity;
use FlexCrm\Modules\Entitlements\Application\Snapshot\SnapshotWireRequestContext;
use Illuminate\Database\PostgresConnection;
use LogicException;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Storage\CommandJournal;

final readonly class VerticalSlotChangeService implements VerticalSlotRepositoryPort
{
    public function __construct(
        private TarifflerAssignmentCommands $commands,
        private SnapshotStore $store,
    ) {}

    public function change(
        object $tx,
        SnapshotWireRequestContext $request,
        AuthorityGrant $grant,
        string $slot,
        ?string $version,
        ?DateTimeImmutable $effectiveAt,
        SnapshotWireIdentity $command,
    ): void {
        if (!$tx instanceof PostgresConnection || $tx->transactionLevel() === 0) {
            throw new LogicException('A slot change requires the snapshot transaction.');
        }
        $epoch = $this->store->nativeEpoch($tx, $grant->spaceId);
        $now = CommandJournal::now($tx);
        if ($effectiveAt !== null && $effectiveAt > $now) {
            throw new WireError('scheduled_slot_change_unavailable', 422, 'Scheduled slot changes require a policy scheduler.');
        }
        if ($grant->expiresAt <= $now) {
            throw new WireError('entitlement_unverifiable', 403, 'Entitlement authorization expired.');
        }
        $this->write($tx, $request, $grant, $epoch, $slot, $version, $effectiveAt ?? $now, $command);
    }

    private function write(
        PostgresConnection $db,
        SnapshotWireRequestContext $request,
        AuthorityGrant $grant,
        int $epoch,
        string $slot,
        ?string $version,
        DateTimeImmutable $from,
        SnapshotWireIdentity $command,
    ): void {
        $account = $grant->accountId;
        $space = $grant->spaceId;
        $subject = new Ref('flexcrm', 'account', $account);
        $active = $db->table('entitlements.trf_assignment_revisions as rev')
            ->join('entitlements.trf_assignments as assignment', static function ($join): void {
                $join->on('assignment.space_id', '=', 'rev.space_id')->on('assignment.id', '=', 'rev.assignment_id');
            })->where('rev.space_id', $space)->where('rev.slot', $slot)->whereNull('rev.service_context')
            ->whereRaw('rev.subject_key = (?::jsonb)::text', [$subject->key()])
            ->whereRaw('rev.valid @> ?::timestamptz AND rev.known @> ?::bigint', [$from->format('Y-m-d\TH:i:s.uP'), $epoch])
            ->get(['assignment.assignment_key', 'assignment.id']);
        if ($active->count() > 1) {
            throw new WireError('entitlement_unverifiable', 403, 'Multiple assignments cover the requested slot.');
        }
        $existing = $active->first();
        if ($version === null && $existing === null) {
            return;
        }

        $key = $existing->assignment_key ?? 'vertical:'.$account.':'.$slot;
        $revision = (int) $db->table('entitlements.trf_assignment_revisions as rev')
            ->join('entitlements.trf_assignments as a', static function ($join): void {
                $join->on('a.space_id', '=', 'rev.space_id')->on('a.id', '=', 'rev.assignment_id');
            })->where('a.space_id', $space)->where('a.assignment_key', $key)
            ->selectRaw('max(greatest(rev.revision, rev.closed_by_revision)) AS revision')->value('revision');
        $actor = new Ref('flexcrm', 'identity', $request->actorId);
        $source = new Ref('flexcrm', 'service', $request->issuerCell);
        $operation = 'vertical:'.hash('sha256', $account."\n".$command->incarnation."\n".$command->key);
        if ($version === null) {
            $this->commands->revoke($db, $space, $key, $from, $revision, $operation, $actor, $source, 'vertical_slot_revoked');

            return;
        }
        $published = $db->table('entitlements.trf_plan_versions as v')->join('entitlements.trf_plans as p', static function ($join): void {
            $join->on('p.space_id', '=', 'v.space_id')->on('p.id', '=', 'v.plan_id');
        })->where('v.space_id', $space)->where('v.id', $version)->where('v.state', 'published')
            ->where('p.family_key', $slot)->whereNull('p.retired_at')->exists();
        if (!$published) {
            throw new WireError('slot_not_purchased', 402, 'The account has no purchased version for the slot.');
        }
        $this->commands->assign($db, $space, $account, $key, $slot, $version, $from, 200, $revision, $operation, $actor, $source);
    }
}
