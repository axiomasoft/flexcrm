<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Billing\Infrastructure\Schedule;

use Billium\Laravel\CommercialClient;
use Billium\Laravel\LedgerClient;
use Billium\Laravel\LegalDocumentsClient;
use Billium\Laravel\MinorMoney;
use Billium\Laravel\Wire\JsonObject;
use Brick\Math\BigInteger;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use FlexCrm\Modules\Billing\Contracts\BillingScopeContext;
use FlexCrm\Modules\Billing\Contracts\SubscriptionSchedule;
use FlexCrm\Modules\Billing\Domain\BillingScope;
use Illuminate\Database\DatabaseManager;
use InvalidArgumentException;
use LogicException;
use stdClass;

/**
 * Single-seller Rust Billium schedule and commercial correction adapter.
 *
 * Uses `CommercialClient`, `LedgerClient`, and `LegalDocumentsClient` strictly
 * over signed HTTP/OpenAPI 3.1 endpoints with zero direct SQL against Billium tables.
 */
final readonly class BilliumScheduleAdapter implements SubscriptionSchedule
{
    /**
     * @param null|Closure(object, DateTimeImmutable): array<string, mixed> $evidenceResolver
     *        Resolves approved frozen tax/rating/rounding evidence for each due period.
     */
    public function __construct(
        private DatabaseManager $databases,
        private BillingScopeContext $scopes,
        private CommercialClient $commercial,
        private LedgerClient $ledger,
        private LegalDocumentsClient $documents,
        private ?Closure $evidenceResolver = null,
    ) {}

    public function materializeDue(DateTimeImmutable $asOf): int
    {
        BillingScope::assertRoot($this->databases);
        $scope = $this->scopes->current();
        $through = $asOf->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z');
        $cursor = null;
        $committed = 0;

        do {
            $page = $this->commercial->dueSchedules($through, $cursor, 100);
            foreach ($page->schedules as $due) {
                if ($this->evidenceResolver === null) {
                    throw new LogicException('Materializing a due schedule period requires approved period evidence.');
                }
                $evidence = ($this->evidenceResolver)($due, $asOf);
                $key = hash('sha256', json_encode([
                    $scope->installationRef, $scope->sellerRef, $scope->environment,
                    $due->scheduleRef, $due->scheduleRevision, $due->cancelGeneration, $due->ordinal,
                ], JSON_THROW_ON_ERROR));
                $this->commercial->materializeNext($key, $through, $due, $evidence);
                $committed++;
            }
            $cursor = $page->nextCursor;
        } while ($cursor !== null);

        return $committed;
    }

    public function currentPeriodEnd(string $scheduleRef, string $occurrenceRef, DateTimeImmutable $asOf): DateTimeImmutable
    {
        $occurrence = $this->commercial->readOccurrence($occurrenceRef)->object('result');
        $occurrence->expect('scheduleRef', $scheduleRef);
        $period = $occurrence->object('period')->object('servicePeriod');
        $start = new DateTimeImmutable($period->string('start'));
        $end = new DateTimeImmutable($period->string('end'));
        $state = $occurrence->optionalString('state') ?? '';
        if ($start > $asOf || $end <= $asOf || in_array($state, ['cancelled', 'superseded'], true)) {
            throw new LogicException('A voluntary downgrade requires an active current Billium period.');
        }

        return $end;
    }

    public function applyRevision(string $scheduleRef, object $approvedRevision, string $componentKind, DateTimeImmutable $effectiveAt): array
    {
        BillingScope::assertRoot($this->databases);
        $purpose = match ($componentKind) {
            'metered_overage' => 'usage_settlement',
            'base_plan', 'vertical' => 'recurring_charge',
            default => throw new InvalidArgumentException('Unknown SaaS subscription component.'),
        };
        if (!$approvedRevision instanceof stdClass) {
            throw new InvalidArgumentException('Approved schedule revision must be a decoded JSON command object.');
        }
        $payload = json_decode(json_encode($approvedRevision, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($payload)
            || ($payload['scheduleRef'] ?? null) !== $scheduleRef
            || ($payload['terms']['purpose'] ?? null) !== $purpose
            || !is_string($payload['commandKey'] ?? null) || $payload['commandKey'] === ''
            || (isset($payload['effectiveAt']) && new DateTimeImmutable((string) $payload['effectiveAt']) != $effectiveAt)) {
            throw new InvalidArgumentException('The approved schedule revision does not match the SaaS boundary or purpose.');
        }
        $commandKey = $payload['commandKey'];
        unset($payload['commandKey'], $payload['effectiveAt']);
        $receipt = $this->commercial->applyScheduleRevision($commandKey, $payload);

        return self::decodeObject($receipt);
    }

    public function applyOverdraftAdjustment(string $route, int $deltaMinor, object $approvedCommand): array
    {
        BillingScope::assertRoot($this->databases);
        if (!$approvedCommand instanceof stdClass) {
            throw new InvalidArgumentException('The approved Billium command must be a decoded JSON object.');
        }
        $payload = json_decode(json_encode($approvedCommand, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($payload) || !is_string($payload['commandKey'] ?? null) || $payload['commandKey'] === '') {
            throw new InvalidArgumentException('The approved Billium command requires a stable commandKey.');
        }
        $key = $payload['commandKey'];

        if (in_array($route, ['amend_draft', 'roll_forward'], true)
            && ($payload['money']['minor'] ?? null) === (string) $deltaMinor
            && ($payload['money']['currency'] ?? null) === 'RUB') {
            $receipt = $this->ledger->adjustObligation(
                $key,
                (string) $payload['billingAccountRef'],
                (string) $payload['obligationRef'],
                (string) $payload['adjustmentRef'],
                MinorMoney::of((string) $deltaMinor, 'RUB'),
                (string) $payload['causeRef'],
            );

            return [
                'receiptRef' => $receipt->receiptRef,
                'replayed' => $receipt->replayed,
                'adjustmentRef' => $receipt->adjustmentRef,
                'obligationRef' => $receipt->obligationRef,
                'revision' => $receipt->revision,
            ];
        }

        if ($route === 'ukd' && $deltaMinor < 0 && isset($payload['ledger']['lines'])
            && is_array($payload['ledger']['lines']) && array_is_list($payload['ledger']['lines'])
            && $this->creditTotal($payload['ledger']['lines'])->isEqualTo(BigInteger::of($deltaMinor)->abs())) {
            unset($payload['commandKey']);
            /** @var array{taxTreatment: 'original_rate'|'approved_current_rate', document: array<string, mixed>, originalLegalDocumentRef: string, ledger: array<string, mixed>} $payload */
            return self::decodeObject($this->documents->issueDocumentCreditNote($key, $payload));
        }

        if ($route === 'ukd' && $deltaMinor > 0 && isset($payload['obligation']) && is_array($payload['obligation'])
            && ($payload['obligation']['money']['currency'] ?? null) === 'RUB'
            && ($payload['obligation']['money']['minor'] ?? null) === (string) $deltaMinor) {
            unset($payload['commandKey']);
            /** @var array{document: array<string, mixed>, originalLegalDocumentRef: string, obligation: array<string, mixed>} $payload */
            return self::decodeObject($this->documents->issuePositiveCorrection($key, $payload));
        }

        throw new InvalidArgumentException('The approved Billium command does not match the overdraft adjustment.');
    }

    /** @param list<array<string, mixed>> $lines */
    private function creditTotal(array $lines): BigInteger
    {
        $total = BigInteger::zero();
        foreach ($lines as $line) {
            $minor = $line['money']['minor'] ?? null;
            if (!is_string($minor) || preg_match('/\A[1-9][0-9]*\z/', $minor) !== 1) {
                throw new InvalidArgumentException('Credit note line minor amount must be a positive decimal string.');
            }
            $total = $total->plus(BigInteger::of($minor));
        }

        return $total;
    }

    /** @return array<string, mixed> */
    private static function decodeObject(JsonObject $object): array
    {
        $decoded = json_decode(json_encode($object->fields(), JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($decoded)) {
            throw new LogicException('Expected JSON object receipt from Billium.');
        }

        return $decoded;
    }
}
