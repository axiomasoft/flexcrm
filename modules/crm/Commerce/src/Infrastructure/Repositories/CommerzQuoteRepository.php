<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Commerce\Infrastructure\Repositories;

use FlexCrm\Modules\Commerce\Infrastructure\CommercePersistenceErrorMapper;
use Commerz\B2b\BusinessUnits\Data\BusinessUnitId;
use Commerz\B2b\Quotes\Contracts\B2bQuotes;
use Commerz\B2b\Quotes\Data\ConvertQuoteToOrder;
use Commerz\B2b\Quotes\Data\NegotiatedQuoteId;
use Commerz\B2b\Quotes\Data\PublishNegotiatedQuote;
use Commerz\B2b\Quotes\Data\QuoteRequestId;
use Commerz\B2b\Quotes\Data\QuoteRequestLineInput;
use Commerz\B2b\Quotes\Data\RequestRenegotiation;
use Commerz\B2b\Quotes\Data\StageQuote;
use Commerz\B2b\Quotes\Data\StagedLineOverride;
use Commerz\B2b\Quotes\Data\StagedQuoteId;
use Commerz\B2b\Quotes\Data\SubmitQuoteRequest;
use Commerz\B2b\Quotes\Data\UpdateStagedQuote;
use Commerz\Context\CommerceContext;
use Commerz\Identity\ActorRef;
use Commerz\Identity\CustomerRef;
use Commerz\Identity\IdempotencyKey;
use Commerz\Identity\SellableRef;
use Commerz\Money\Currency;
use Commerz\Money\Money;
use Commerz\Ports\Delivery\Data\Address;
use Commerz\Stores\Data\ChannelId;
use DateTimeImmutable;
use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Kernel\Money\ZeroFloatAssertion;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Commerce\Domain\Problems\CommerceProblems;
use FlexCrm\Modules\Commerce\Infrastructure\CrmCustomerDirectoryAdapter;

final readonly class CommerzQuoteRepository
{
    public function __construct(
        private ScopedDatabasePort $database,
        private B2bQuotes $quotes,
        private CommerzCatalogRepository $catalog,
        private CrmCustomerDirectoryAdapter $customers,
    ) {}

    public function change(array $store, string $operation, ?array $quote, array $input): array
    {
        $actor = ActorRef::of('user', $store['actor_id'] ?? throw CommerceProblems::denied());
        if ($operation === 'request') {
            return ['quote_request', $this->submit($store, $input)];
        }
        $this->assertBusinessUnit($store, $quote['business_unit_id']);
        if (in_array($operation, ['stage', 'update', 'approve', 'convert'], true)) {
            $this->assertQuoteLines($store, $quote);
        }

        return match ($operation) {
            'stage' => ['staged_quote', $this->quotes->stage(new StageQuote(
                new QuoteRequestId($quote['id']), $actor, self::validUntil($input),
                lineOverrides: $this->overrides($quote['currency'], $input['lines'] ?? []),
                sellerNote: $input['note'] ?? null,
            ))->id->value],
            'update' => ['staged_quote', $this->quotes->updateStaged(new UpdateStagedQuote(
                new StagedQuoteId($quote['id']), $actor, self::validUntil($input),
                lineOverrides: isset($input['lines']) ? $this->overrides($quote['currency'], $input['lines']) : null,
                sellerNote: $input['note'] ?? null,
            ))->id->value],
            'approve' => ['negotiated_quote', $this->quotes->publish(new PublishNegotiatedQuote(
                new StagedQuoteId($quote['id']), $actor,
            ))->id->value],
            'renegotiate' => ['staged_quote', $this->quotes->requestRenegotiation(new RequestRenegotiation(
                new NegotiatedQuoteId($quote['id']), CustomerRef::fromString($quote['buyer_ref']), $input['comment'], $actor,
            ))->stagedQuote->id->value],
            'convert' => ['orders', $this->convert($quote, $actor)],
            'cancel' => ['quote_request', $this->cancel($quote)],
            default => throw CommerceProblems::invalid(),
        };
    }

    private function submit(array $store, array $input): string
    {
        $this->assertBusinessUnit($store, $input['business_unit_id']);
        $buyer = CustomerRef::of('crm_contact', $input['buyer_id']);
        if ($this->customers->find($buyer) === null) {
            throw CommerceProblems::missing();
        }
        $currency = $input['currency'] ?? $store['default_currency'];
        $context = CommerceContext::for(new ChannelId($store['channel_id']), Currency::of($currency), $store['default_locale'])
            ->withCustomer($buyer);
        $lines = [];
        foreach ($input['lines'] as $line) {
            $this->catalog->assertSellable($store, $line['variant_id']);
            $lines[] = new QuoteRequestLineInput(
                $line['line_id'],
                SellableRef::of('variant', $line['variant_id']),
                $line['quantity'],
                isset($line['unit_price_minor']) ? Money::ofMinor(ZeroFloatAssertion::parseMinorUnitsInt($line['unit_price_minor']), $currency) : null,
            );
        }

        return $this->quotes->submitRequest(new SubmitQuoteRequest(
            new BusinessUnitId($input['business_unit_id']), $buyer, $context, $lines, buyerNote: $input['note'] ?? null,
            shippingAddress: self::address($input['shipping_address'] ?? null),
            billingAddress: self::address($input['billing_address'] ?? null),
        ))->id->value;
    }

    private static function address(?array $data): ?Address
    {
        return $data === null ? null : new Address(
            $data['country'], $data['region'] ?? null, $data['city'], $data['postal_code'] ?? null,
            $data['lines'], $data['recipient'] ?? null, $data['phone'] ?? null,
        );
    }

    private function assertBusinessUnit(array $store, string $unit): void
    {
        $links = $this->database->connection()->table('commerce.cmz_entity_links')->useWritePdo()->where([
            'link_code' => 'flexcrm.channel_business_unit', 'left_type' => 'channel',
            'right_type' => 'business_unit', 'right_id' => $unit,
        ]);
        if (!(clone $links)->where('left_id', $store['channel_id'])->exists()
            || $links->where('left_id', '<>', $store['channel_id'])->exists()) {
            throw CommerceProblems::missing();
        }
    }

    private function assertQuoteLines(array $store, array $quote): void
    {
        $json = $quote['locked_lines'] ?? $quote['priced_lines'] ?? $quote['lines'];
        foreach (json_decode($json, true, flags: JSON_THROW_ON_ERROR) as $line) {
            $ref = $line['sellable']['ref'] ?? $line['sellable_ref'] ?? $line['sellable'];
            $sellable = SellableRef::fromString($ref);
            if ($sellable->type !== 'variant') {
                throw CommerceProblems::missing();
            }
            $this->catalog->assertSellable($store, $sellable->id);
        }
    }

    private function convert(array $quote, ActorRef $actor): string
    {
        $id = new NegotiatedQuoteId($quote['id']);
        $result = $this->quotes->convertToOrder(new ConvertQuoteToOrder(
            $id, CustomerRef::fromString($quote['buyer_ref']), idempotencyKey: IdempotencyKey::of('flexcrm-quote:'.$quote['id']),
            actor: $actor,
        ));

        return substr($result->orderRef, strlen('order:'));
    }

    private function cancel(array $quote): string
    {
        if ($quote['status'] !== 'submitted') {
            throw CommerceProblems::conflict();
        }
        $db = $this->database->connection();
        $db->table('commerce.cmz_b2b_quote_requests')->where('id', $quote['id'])->update([
            'status' => 'canceled', 'updated_at' => $db->raw('pg_catalog.statement_timestamp()'),
        ]);

        return $quote['id'];
    }

    private static function validUntil(array $input): ?DateTimeImmutable
    {
        return isset($input['valid_until']) ? new DateTimeImmutable($input['valid_until']) : null;
    }

    private function overrides(string $currency, array $lines): array
    {
        return array_map(static fn (array $line): StagedLineOverride => new StagedLineOverride(
            $line['line_id'],
            isset($line['unit_price_minor']) ? Money::ofMinor(ZeroFloatAssertion::parseMinorUnitsInt($line['unit_price_minor']), $currency) : null,
            $line['quantity'] ?? null,
        ), $lines);
    }
}
