<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Application\Actions;

use FlexCrm\Modules\Organization\Domain\Problems\OrganizationProblems;
use Closure;
use FlexCrm\Modules\Organization\Application\Ports\CustodyEffectStore;
use FlexCrm\Modules\Organization\Application\Ports\CustodyIntentStore;
use FlexCrm\Modules\Organization\Application\Ports\OrgTransaction;
use FlexCrm\Modules\Organization\Application\Services\QuotaCustodyFence;
use FlexCrm\Modules\Organization\Contracts\MemberAuthority;
use FlexCrm\Modules\Organization\Domain\OrgIdentifier;
use InvalidArgumentException;

final readonly class AcquireQuotaCustodyAction
{
    private QuotaCustodyFence $fence;

    public function __construct(
        private OrgTransaction $transactions,
        private CustodyEffectStore $effects,
        CustodyIntentStore $intents,
        ?QuotaCustodyFence $fence = null,
        private ?MemberAuthority $authority = null,
    ) {
        $this->fence = $fence ?? new QuotaCustodyFence($transactions, $effects, $intents);
    }

    /**
     * @param  array<string, mixed>  $claims
     * @param  Closure(string): void  $stageLocal
     * @param  Closure(string, string): void  $finalizeLocal
     */
    public function execute(
        array $claims,
        string $key,
        string $metric,
        ?string $holder,
        string $localInputDigest,
        Closure $stageLocal,
        Closure $finalizeLocal,
        ?Closure $remainingMs = null,
    ): bool {
        $this->effects->refuseInsideTransaction();
        $ctx = $this->effects->validateClaims($claims);
        if (($holder === null ? $metric !== 'org.companies.max' : !OrgIdentifier::isUuidV7($holder))
            || preg_match('/\A[A-Za-z0-9:._-]{1,128}\z/', $key) !== 1
            || !in_array($metric, ['org.seats.max', 'org.companies.max'], true)) {
            throw new InvalidArgumentException('Invalid tenant occupancy operation.');
        }

        $seat = $metric === 'org.seats.max';
        $acquire = $seat ? 'cp.quotas.acquire_seat' : 'cp.quotas.acquire_capacity';
        $release = $seat ? 'cp.quotas.release_seat' : 'cp.quotas.release_capacity';
        $holderField = $seat ? 'seat_holder_id' : 'resource_id';
        $scopeInput = ['account_id' => $ctx['account_id'], 'metric_key' => $metric];
        $durable = $scopeInput + [$holderField => $holder, 'local_input_digest' => $localInputDigest];

        $record = $this->transactions->run(function () use ($ctx, $acquire, $key, $durable, $stageLocal, $seat, $holder): array {
            $effect = $this->fence->lockEffect($ctx, $acquire, $key, $durable);
            $first = $effect['status'] === 'pending';
            if ($first) {
                $stageLocal($effect['operation_id']);
            }
            if ($seat && $holder !== null && ($first || $effect['status'] === 'submitting')) {
                $effect['seat_preset'] = $this->pinnedSeatPreset($ctx, $effect['operation_id'], $holder, $first);
                if ($effect['seat_preset'] !== null) {
                    // Only the submitting result carries the attestation. The original digest stays stable.
                    $durable['seat_preset'] = $effect['seat_preset'];
                }
            }
            if ($first) {
                $this->fence->transition($effect, 'submitting', data: $durable);
                $effect['status'] = 'submitting';
            }

            return $effect;
        });

        if ($record['status'] === 'completed') {
            return false;
        }
        if ($record['status'] === 'failed') {
            throw $record['remote_status'] === 402
                ? OrganizationProblems::fromCode('quota_exceeded', 402)
                : OrganizationProblems::fromCode('custody_failed', 409);
        }

        $this->fence->requireSubmitting($record);
        $holder ??= $record['operation_id'];
        $input = $scopeInput + [$holderField => $holder];
        if (isset($record['seat_preset'])) {
            $input['seat_preset'] = $record['seat_preset'];
        }
        $reply = $this->effects->sendQuotaCommand(
            $acquire, $ctx['claims'], $record['operation_id'], $seat ? $input : $input + ['delta' => 1], $remainingMs,
        );
        if ($reply['outcome'] === 'not_applied' && $reply['status'] === 402 && $reply['error_code'] === 'quota_exceeded') {
            $this->transactions->run(function () use ($ctx, $acquire, $key, $durable, $reply): void {
                $effect = $this->fence->lockEffect($ctx, $acquire, $key, $durable);
                if ($effect['status'] === 'submitting') {
                    $this->fence->transition($effect, 'failed', $reply, error: 'quota_exceeded');
                }
            });
            throw OrganizationProblems::fromCode('quota_exceeded', 402);
        }
        if ($reply['outcome'] === 'not_applied' && $reply['error_code'] === 'command_in_progress') {
            throw OrganizationProblems::fromCode('command_in_progress', 409, true);
        }
        $allocation = $reply['data']['allocation_ref'] ?? null;
        if ($reply['outcome'] !== 'applied' || ($reply['data'][$holderField] ?? null) !== $holder
            || !is_string($allocation) || !QuotaCustodyFence::isAllocation($allocation)) {
            throw OrganizationProblems::fromCode('control_plane_unavailable', 503, true);
        }

        return $this->fence->finalizeOrCompensate($ctx, $acquire, $release, $key, $durable, $input, $allocation, $reply, $finalizeLocal);
    }

    /** The main effect's input digest remains unchanged. Its locked operation ID owns this local proof. */
    private function pinnedSeatPreset(array $ctx, string $operation, string $holder, bool $first): ?string
    {
        $claims = $ctx['claims'];
        $preset = MemberAuthority::LEGACY_SEAT_PRESETS[$claims['active_role_slug'] ?? ''] ?? null;
        if ($preset === null) {
            return null;
        }
        $proof = array_intersect_key($claims, array_flip([
            'account_id', 'incarnation', 'company_id', 'company_mode', 'actor_id', 'active_role_id',
            'active_role_slug', 'role_revision', 'access_epoch', 'org_epoch', 'policy_epoch',
        ])) + ['seat_holder_id' => $holder, 'seat_preset' => $preset];
        $marker = $this->effects->prepareOperation($ctx['account_id'], $ctx['company_id'], 'org.seat.authority', $operation, $proof);
        if ($marker['status'] === 'pending') {
            if ($first && $this->authority?->seatPreset($claims) === $preset) {
                $this->fence->transition($marker, 'completed', data: ['seat_preset' => $preset]);

                return $preset;
            }
            // An unmarked legacy submission must replay exactly its original command.
            $this->fence->transition($marker, 'failed', error: 'seat_preset_unconfirmed');

            return null;
        }

        return !$first && $marker['status'] === 'completed' ? $preset : null;
    }
}
