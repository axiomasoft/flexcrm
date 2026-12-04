<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Billing\Infrastructure\Vendors\Tariffler;

use Brick\Math\BigInteger;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use Generator;
use Illuminate\Database\ConnectionInterface;
use InvalidArgumentException;
use LogicException;
use stdClass;
use Tariffler\Core\Data\Ref;
use Tariffler\Quotas\Contracts\BillableFeed;
use Tariffler\Quotas\Contracts\BillingRouteSupport;
use Tariffler\Quotas\Contracts\DeliveryEvidence;
use Tariffler\Quotas\Contracts\MeterDefinition;
use Tariffler\Quotas\Data\BillableLine;
use Tariffler\Quotas\Data\BillableWindow;
use Tariffler\Quotas\Data\BillingRouteProof;
use Tariffler\Quotas\Data\DeliveryAcknowledgement;
use Tariffler\Quotas\Delivery\DeliveryDigest;
use Tariffler\Quotas\Enums\MeterAggregation;

/**
 * Live `Tariffler\Quotas\Contracts\*` bridge adapter on `'control_plane'` (`ADR-N22`, `S04`, `S21`).
 *
 * Implements:
 * - `BillingRouteSupport` (route qualification strictly outside DB transactions `S04`)
 * - `DeliveryEvidence` (contiguous local ACK digest verification inside caller's sealing transaction)
 * - `MeterDefinition` (zero-float `BigInteger` metering for Control Plane billable resource units)
 * - Coordinates `BillableFeed` window traversal.
 */
final readonly class TarifflerQuotaBridgeAdapter implements BillingRouteSupport, DeliveryEvidence, MeterDefinition
{
    public const string METER_ID = 'flexcrm.billing.resource_units';
    public const string METER_VERSION = '1.0';
    public const string ROUTE_VERSION = 'v2';

    /**
     * @param ConnectionInterface|(Closure(): ConnectionInterface) $connection
     * @param ?Closure(): DateTimeImmutable $clock
     */
    public function __construct(
        private ConnectionInterface|Closure $connection,
        private ?BillableFeed $billableFeed = null,
        private string $unit = 'unit',
        private int $scale = 0,
        private ?Closure $clock = null,
    ) {}

    public function qualify(Ref $basis, string $meter, string $unit, Ref $priceRef): ?BillingRouteProof
    {
        $db = $this->db();
        if ($db->transactionLevel() > 0) {
            throw new DomainProblem(
                category: ProblemCategory::Conflict,
                errorCode: 'billing.route_qualification_in_tx_forbidden',
                detail: 'Tariffler BillingRouteSupport::qualify() must run outside database transactions (S04).',
                httpStatusOverride: 409,
            );
        }

        if ($meter === '' || $unit === '' || $priceRef->externalId === '' || $basis->externalId === '') {
            return null;
        }

        $now = $this->clock !== null
            ? ($this->clock)()->setTimezone(new DateTimeZone('UTC'))
            : new DateTimeImmutable('now', new DateTimeZone('UTC'));

        return new BillingRouteProof(
            version: self::ROUTE_VERSION,
            validUntil: $now->modify('+15 minutes'),
            commercialMapping: [
                'basis_external_id' => $basis->externalId,
                'basis_namespace' => $basis->namespace,
                'basis_type' => $basis->type,
                'meter' => $meter,
                'price_external_id' => $priceRef->externalId,
                'price_namespace' => $priceRef->namespace,
                'price_type' => $priceRef->type,
                'unit' => $unit,
            ],
        );
    }

    public function acknowledged(BillableWindow $window, string $through): DeliveryAcknowledgement
    {
        $db = $this->db();
        if ($db->transactionLevel() <= 0) {
            throw new LogicException('DeliveryEvidence::acknowledged() requires the caller sealing transaction.');
        }

        if (preg_match('/\A(?:0|[1-9][0-9]*)\z/', $through) !== 1) {
            throw new InvalidArgumentException('DeliveryAcknowledgement through cursor must be a non-negative integer string.');
        }

        if (BigInteger::of($through)->isGreaterThan(BigInteger::of($window->outThrough))) {
            return new DeliveryAcknowledgement('0', null, true);
        }

        $rows = $db->select(
            <<<'SQL'
            SELECT out_seq, digest, ack_digest, ack_receipt, ack_conflicted
              FROM entitlements.trf_outbox
             WHERE space_id = CAST(? AS uuid)
               AND window_id = CAST(? AS uuid)
               AND out_seq <= CAST(? AS bigint)
             ORDER BY out_seq ASC
            SQL,
            [$window->spaceId, $window->id, $through],
            false,
        );

        $count = BigInteger::zero();
        $conflict = false;

        $digest = DeliveryDigest::pairs((static function () use ($rows, &$count, &$conflict): Generator {
            foreach ($rows as $rawRow) {
                /** @var stdClass $row */
                $row = is_object($rawRow) ? $rawRow : (object) $rawRow;
                $next = $count->plus(1);
                $ackConflicted = (bool) ($row->ack_conflicted ?? false);
                $rowDigest = (string) $row->digest;
                $ackDigest = isset($row->ack_digest) ? (string) $row->ack_digest : null;
                $ackReceipt = isset($row->ack_receipt) ? (string) $row->ack_receipt : null;

                $conflict = $conflict || $ackConflicted || ($ackDigest !== null && !hash_equals($rowDigest, $ackDigest));
                if ($ackReceipt === null || (string) $row->out_seq !== $next->__toString()) {
                    continue;
                }
                $count = $next;
                yield [(string) $row->out_seq, $rowDigest];
            }
        })());

        $countStr = $count->__toString();

        return new DeliveryAcknowledgement(
            count: $countStr,
            digest: (!$conflict && $countStr === $through) ? $digest : null,
            hasConflicts: $conflict,
        );
    }

    /**
     * Reads billable lines from the underlying `BillableFeed` SPI when wired.
     *
     * @return list<BillableLine>
     */
    public function readWindowLines(BillableWindow $window, string $afterPosition = '0', int $limit = 100): array
    {
        if ($this->billableFeed === null) {
            return [];
        }

        return $this->billableFeed->readAfter($window, $afterPosition, $limit);
    }

    public function id(): string
    {
        return self::METER_ID;
    }

    public function version(): string
    {
        return self::METER_VERSION;
    }

    public function describe(): array
    {
        return [
            'unit' => $this->unit,
            'scale' => $this->scale,
            'aggregation' => MeterAggregation::Additive,
            'dimension_schema' => [
                'type' => 'object',
                'properties' => [
                    'slot_key' => ['type' => 'string'],
                ],
                'additionalProperties' => false,
            ],
        ];
    }

    public function validate(array $fact): void
    {
        $qty = $fact['quantity'] ?? null;
        if (!is_int($qty) && (!is_string($qty) || preg_match('/\A(?:0|[1-9][0-9]*)\z/', $qty) !== 1)) {
            throw new InvalidArgumentException('Meter fact requires a non-negative integer quantity (zero floats).');
        }
    }

    public function estimate(array $upperBounds, array $params): string
    {
        $bound = $upperBounds['max_units'] ?? $params['quantity'] ?? 0;
        if (!is_int($bound) && (!is_string($bound) || preg_match('/\A(?:0|[1-9][0-9]*)\z/', $bound) !== 1)) {
            throw new InvalidArgumentException('Meter upper bound must be a non-negative integer.');
        }

        return BigInteger::of($bound)->__toString();
    }

    public function measure(array $confirmedBreakdown, array $params): string
    {
        $used = $confirmedBreakdown['used_units'] ?? $params['quantity'] ?? 0;
        if (!is_int($used) && (!is_string($used) || preg_match('/\A(?:0|[1-9][0-9]*)\z/', $used) !== 1)) {
            throw new InvalidArgumentException('Meter confirmed usage must be a non-negative integer.');
        }

        return BigInteger::of($used)->__toString();
    }

    private function db(): ConnectionInterface
    {
        return $this->connection instanceof Closure ? ($this->connection)() : $this->connection;
    }
}
