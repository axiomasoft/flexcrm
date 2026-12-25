<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Infrastructure\Tariffler;

use Brick\Math\BigInteger;
use FlexCrm\Modules\Entitlements\Domain\Limit;
use FlexCrm\Modules\Entitlements\Infrastructure\Database\CentralDatabase;
use Generator;
use Illuminate\Database\PostgresConnection;
use Illuminate\Database\Query\Builder;
use InvalidArgumentException;
use LogicException;
use Tariffler\Quotas\Contracts\DeliveryEvidence;
use Tariffler\Quotas\Data\BillableWindow;
use Tariffler\Quotas\Data\DeliveryAcknowledgement;
use Tariffler\Quotas\Delivery\DeliveryDigest;

final readonly class FlexCrmDeliveryEvidence implements DeliveryEvidence
{
    public function __construct(private CentralDatabase $database) {}

    public function acknowledged(BillableWindow $window, mixed $through): DeliveryAcknowledgement
    {
        $db = $this->database->verifiedControlPlane(direct: true);
        if ($db->transactionLevel() === 0) {
            throw new LogicException('Delivery evidence requires the sealing transaction.');
        }

        $through = Limit::decimal($through);
        if (BigInteger::of($through)->isGreaterThan(Limit::decimal($window->outThrough))) {
            return new DeliveryAcknowledgement('0', null, true);
        }

        if (!$this->windowExists($db, $window)) {
            return new DeliveryAcknowledgement('0', null, true);
        }
        $query = $this->outbox($db, $window)->where('out_seq', '<=', $through)->orderBy('out_seq');
        $count = BigInteger::zero();
        $conflict = false;
        $digest = DeliveryDigest::pairs((static function () use ($query, &$count, &$conflict): Generator {
            foreach ($query->cursor() as $row) {
                $next = $count->plus(1);
                $conflict = $conflict || $row->ack_conflicted
                    || ($row->ack_digest !== null && !hash_equals($row->digest, $row->ack_digest));
                if ($row->ack_receipt === null || (string) $row->out_seq !== (string) $next) {
                    continue;
                }
                $count = $next;
                yield [(string) $row->out_seq, $row->digest];
            }
        })());

        return new DeliveryAcknowledgement((string) $count, !$conflict && (string) $count === $through ? $digest : null, $conflict);
    }

    /** Persist a receipt already authenticated and matched to this Billium destination by the export worker. */
    public function recordAcknowledgement(BillableWindow $window, mixed $position, string $digest, string $receipt): bool
    {
        $position = Limit::decimal($position);
        if ($position === '0' || BigInteger::of($position)->isGreaterThan(Limit::decimal($window->outThrough))
            || $receipt === '' || preg_match('/\A[0-9a-f]{64}\z/', $digest) !== 1) {
            throw new InvalidArgumentException('Invalid billable delivery receipt.');
        }

        $db = $this->database->verified();
        if ($db->getConfig('username') !== 'cp_worker') {
            throw new LogicException('Only the billable delivery worker can record acknowledgements.');
        }

        return $db->transaction(function () use ($db, $window, $position, $digest, $receipt): bool {
            if (!$this->windowExists($db, $window)) {
                return false;
            }
            $line = $this->outbox($db, $window)->where('out_seq', $position);
            $row = $line->lock('for update nowait')->first();
            if ($row === null || $row->ack_conflicted) {
                return false;
            }

            if (!hash_equals($row->digest, $digest) || ($row->ack_receipt !== null && $row->ack_receipt !== $receipt)) {
                $line->update(['ack_conflicted' => true]);
                return false;
            }
            if ($row->ack_receipt === null) {
                $line->update(['ack_digest' => $digest, 'ack_receipt' => $receipt]);
            }

            return true;
        });
    }

    private function outbox(PostgresConnection $db, BillableWindow $window): Builder
    {
        return $db->table('entitlements.trf_outbox')->useWritePdo()
            ->where('space_id', $window->spaceId)->where('window_id', $window->id);
    }

    private function windowExists(PostgresConnection $db, BillableWindow $window): bool
    {
        return $db->table('entitlements.trf_stream_windows')->useWritePdo()
            ->where('space_id', $window->spaceId)->where('id', $window->id)
            ->where('export_partition', $window->exportPartition)->where('period_ref', $window->periodRef)
            ->where('environment', $window->environment)
            ->whereRaw('seller_ref IS NOT DISTINCT FROM ?::jsonb', [$window->seller?->key()])
            ->whereRaw('billium_source_ref IS NOT DISTINCT FROM ?::jsonb', [$window->billiumSource?->key()])
            ->exists();
    }
}
