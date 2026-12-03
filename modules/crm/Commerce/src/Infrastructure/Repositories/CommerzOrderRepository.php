<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Commerce\Infrastructure\Repositories;

use FlexCrm\Modules\Commerce\Infrastructure\CommercePersistenceErrorMapper;
use Commerz\B2b\Quotes\Contracts\OrderPlacementPort;
use Commerz\B2b\Quotes\Data\PlacedB2bOrder;
use Commerz\B2b\Quotes\Data\PlaceLockedQuoteOrder;
use Commerz\Identity\ActorRef;
use Commerz\Sales\Checkout\Contracts\Checkout;
use Commerz\Sales\Checkout\Data\PlaceOrder;
use Commerz\Sales\OrderChanges\Contracts\OrderChanges;
use Commerz\Sales\OrderChanges\Data\AddOrderChangeAction;
use Commerz\Sales\OrderChanges\Data\ChangeLineQuantityAction;
use Commerz\Sales\OrderChanges\Data\CompensationPreference;
use Commerz\Sales\OrderChanges\Data\CreateOrderChange;
use Commerz\Sales\OrderChanges\Enums\NegativeDeltaStrategy;
use Commerz\Sales\OrderChanges\Enums\PositiveDeltaStrategy;
use Commerz\Sales\Orders\Contracts\Orders;
use Commerz\Sales\Orders\Data\CancelOrder;
use Commerz\Sales\Orders\Data\DraftLine;
use Commerz\Sales\Orders\Data\DraftOrder;
use Commerz\Sales\Orders\Data\OrderId;
use Commerz\Sales\Orders\Data\OrderLineId;
use Commerz\Sales\Orders\Enums\CancelReason;
use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Commerce\Domain\Problems\CommerceProblems;

final readonly class CommerzOrderRepository implements OrderPlacementPort
{
    public function __construct(
        private Checkout $checkout,
        private Orders $orders,
        private OrderChanges $changes,
        private ScopedDatabasePort $database,
    ) {}

    public function placeLockedQuote(PlaceLockedQuoteOrder $request): PlacedB2bOrder
    {
        $company = $this->database->scope()->scopeId;
        if ($company === null || !$this->database->connection()->table('commerce.tcom_company_stores')->useWritePdo()->where([
            'company_id' => $company, 'channel_id' => $request->context->channel->value, 'is_active' => true,
        ])->exists()) {
            throw CommerceProblems::denied();
        }
        $cart = $this->orders->draft(new DraftOrder(
            $request->context,
            array_map(static fn ($line): DraftLine => new DraftLine($line->sellable->ref, $line->quantity), $request->lines),
            $request->actor,
            $request->codes,
            $request->shippingAddress,
            $request->billingAddress,
            $request->deliveryMethod,
        ))->id;
        $order = $this->checkout->place(new PlaceOrder($cart, $request->lockedTotals->total, actor: $request->actor));
        $due = $request->paymentSchedule?->finalDueAt;
        if ($due !== null) {
            $this->database->connection()->table('commerce.cmz_orders')->where([
                'id' => $order->id->value, 'channel_id' => $request->context->channel->value,
            ])->update(['payment_due_at' => $due->format('Y-m-d H:i:s.uP')]);
        }

        return new PlacedB2bOrder('order:'.$order->id->value, $order->number, $request->lockedTotals->total, $due);
    }

    public function change(array $store, string $operation, array $order, array $input): void
    {
        $actor = ActorRef::of('user', $store['actor_id'] ?? throw CommerceProblems::denied());
        $id = new OrderId($order['id']);
        if ($operation === 'cancel') {
            if ($order['state'] !== 'cancelled') {
                $this->orders->cancel(new CancelOrder($id, CancelReason::Operator, $actor));
            }

            return;
        }

        $db = $this->database->connection();
        $line = $db->table('commerce.cmz_order_lines')->useWritePdo()->where([
            'order_id' => $order['id'], 'id' => $input['line_id'],
        ])->first(['id']);
        if ($line === null) {
            throw CommerceProblems::missing();
        }
        $draft = $this->changes->create(new CreateOrderChange($id, $input['note'] ?? null, $actor));
        $this->changes->addAction(new AddOrderChangeAction(
            $draft->id, new ChangeLineQuantityAction(new OrderLineId($line->id), $input['quantity']), $actor,
        ));
        $this->changes->confirm($draft->id, $input['version'], new CompensationPreference(
            PositiveDeltaStrategy::Deferred, NegativeDeltaStrategy::Deferred,
        ), actor: $actor);
    }
}
