<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Billing\Presentation\Http;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Billing\Application\Contracts\CheckoutOrderRepository;
use FlexCrm\Modules\Billing\Application\Services\CheckoutOrders;
use FlexCrm\Modules\Billing\Application\Services\StorefrontPricing;
use FlexCrm\Modules\Billing\Domain\ValueObjects\CheckoutOrder;
use Illuminate\Http\Request;
use JsonException;
use Psr\Clock\ClockInterface;

final readonly class StorefrontController
{
    public function __construct(private StorefrontPricing $pricing, private ClockInterface $clock) {}

    public function catalog(): array
    {
        return $this->pricing->catalog();
    }

    public function preview(Request $request): array
    {
        [$lines, $cycle] = $this->cart($request);

        return $this->pricing->preview($lines, $cycle);
    }

    public function place(Request $request, CheckoutOrders $orders): array
    {
        [$lines, $cycle] = $this->cart($request);
        $key = $request->headers->get('Idempotency-Key') ?? '';

        return $orders->place($this->owner($request), $key, $lines, $cycle)->receipt($this->clock->now());
    }

    public function show(Request $request, CheckoutOrderRepository $orders, string $order): array
    {
        return $orders->get($this->owner($request), $order)->receipt($this->clock->now());
    }

    public function index(Request $request, CheckoutOrderRepository $orders): array
    {
        $now = $this->clock->now();

        return ['orders' => array_map(static fn (CheckoutOrder $order) => $order->receipt($now),
            $orders->recent($this->owner($request)))];
    }

    public function pay(Request $request, CheckoutOrders $orders, string $order): array
    {
        $body = $this->body($request);
        if (array_keys($body) !== ['quote_hash'] || !is_string($body['quote_hash'])
            || !preg_match('/\A[0-9a-f]{64}\z/', $body['quote_hash'])) {
            throw self::invalid();
        }

        return $orders->pay($this->owner($request), $order, $body['quote_hash']);
    }

    private function owner(Request $request): string
    {
        $actor = $request->attributes->get('idp.actor');
        $user = $request->user('sanctum');
        if (!is_string($actor) || !UuidV7::isValid($actor) || $user?->getAuthIdentifier() !== $actor
            || $user->email_verified_at === null) {
            throw new DomainProblem(ProblemCategory::Authorization, 'billing.verified_owner_required',
                'Verify your email address before placing an order.');
        }

        return $actor;
    }

    /** @return array{list<array<string,mixed>>, string} */
    private function cart(Request $request): array
    {
        $body = $this->body($request);
        if (array_diff_key($body, ['lines' => true, 'billing_cycle' => true]) !== []
            || !is_array($body['lines'] ?? null) || !array_is_list($body['lines']) || count($body['lines']) > 100
            || (array_key_exists('billing_cycle', $body) && !is_string($body['billing_cycle']))) {
            throw self::invalid();
        }

        return [$body['lines'], $body['billing_cycle'] ?? 'monthly'];
    }

    private function body(Request $request): array
    {
        $raw = $request->getContent();
        if (!$request->isJson() || strlen($raw) > 16384) {
            throw self::invalid();
        }
        try {
            $canonical = (new JcsCanonicalizer())->canonicalize($raw, zeroFloat: true);
            $input = json_decode($canonical, false, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw self::invalid();
        }
        if (!$input instanceof \stdClass || (property_exists($input, 'lines') && !is_array($input->lines))) {
            throw self::invalid();
        }

        return json_decode($canonical, true, 8, JSON_THROW_ON_ERROR);
    }

    private static function invalid(): DomainProblem
    {
        return new DomainProblem(ProblemCategory::Validation, 'billing.invalid_checkout_request',
            'Submit the order fields as a JSON object.');
    }
}
