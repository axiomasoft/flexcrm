<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Commerce\Presentation\Http\Requests;

use Closure;
use FlexCrm\Modules\Access\Contracts\AccessPipeline;
use FlexCrm\Modules\Access\Contracts\PreparedAuthorization;
use FlexCrm\Modules\Commerce\Domain\Problems\CommerceProblems;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Authorization for the specialized order routes outside CommerceController. */
final readonly class CommerceOperationAccess
{
    public function __construct(private AccessPipeline $access) {}

    public function handle(Request $request, Closure $next): Response
    {
        $route = $request->route()?->getName();
        [$permission, $feature] = match ($route) {
            'commerce.orders.reconcile_stock' => ['commerce.order.reconcile', 'commerce.inventory.enabled'],
            'commerce.orders.payments.start' => ['commerce.payment.initiate', 'commerce.enabled'],
            'commerce.orders.payments.show', 'commerce.orders.returns.index' => ['commerce.order.view', 'commerce.enabled'],
            'commerce.orders.returns.store', 'commerce.orders.returns.receive' => ['commerce.order.reconcile', 'commerce.enabled'],
            'commerce.stock_documents.preview_variance' => ['commerce.stock.view', 'commerce.inventory.enabled'],
            default => throw CommerceProblems::denied(),
        };
        $input = $request->isMethodSafe() ? null : ($request->isJson() ? $request->json() : $request->request)->all();
        $grant = $this->access->prepare($permission, self::inputPaths($input ?? []), $feature, input: $input);
        self::assertCompanyGrant($grant);
        if ($route === 'commerce.orders.returns.store' && isset($input['refundAmountMinor'])) {
            $refund = $this->access->prepare('commerce.refund.issue', [], $feature, input: []);
            self::assertCompanyGrant($refund);
            if (!$grant->sameAuthority($refund)) {
                throw CommerceProblems::denied();
            }
        }

        return $this->access->execute($grant, static fn (): Response => $next($request));
    }

    public static function assertCompanyGrant(PreparedAuthorization $grant): void
    {
        if (!$grant->allowsWholeCompany() || ($grant->mutation && $grant->staleEntitlements)) {
            throw CommerceProblems::denied();
        }
    }

    /** @return list<string> */
    public static function inputPaths(array $input, string $parent = ''): array
    {
        $paths = [];
        foreach ($input as $key => $value) {
            $path = is_int($key) ? $parent : ($parent === '' ? $key : $parent.'.'.$key);
            $paths[] = $path;
            if (is_array($value)) {
                array_push($paths, ...self::inputPaths($value, $path));
            }
        }

        return array_unique($paths);
    }
}
