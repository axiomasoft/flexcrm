<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Commerce\Tests\Unit;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Access\Contracts\AccessPipeline;
use FlexCrm\Modules\Access\Contracts\PreparedAuthorization;
use FlexCrm\Modules\Access\Contracts\ResolvedFieldPolicy;
use FlexCrm\Modules\Commerce\Presentation\Http\Requests\CommerceOperationAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CommerceOperationAccessTest extends TestCase
{
    public static function admissions(): iterable
    {
        yield 'same admission' => [[], true];
        yield 'different session' => [['sessionId' => 'other'], false];
        yield 'revoked policy' => [['policyEpoch' => 2], false];
        yield 'different tenant' => [['accountId' => 'other'], false];
        yield 'different connection' => [['connection' => new \stdClass()], false];
        yield 'only own rows' => [['dataScope' => 'own'], false];
        yield 'wrong company' => [['companyScopeIds' => ['other']], false];
        yield 'stale refund entitlement' => [['staleEntitlements' => true], false];
    }

    #[DataProvider('admissions')]
    public function testRefundRequiresTwoCurrentGrantsFromOneAdmission(array $changes, bool $allowed): void
    {
        $request = Request::create('/', 'POST', ['refundAmountMinor' => 50]);
        $route = (new Route('POST', '/', static fn () => null))->name('commerce.orders.returns.store');
        $request->setRouteResolver(static fn () => $route);
        $grant = new PreparedAuthorization(new \stdClass(), 'account', 'company', 'actor', 'user', 'actor',
            'role', 'owner', 'session', 'assignment', 1, 1, 1, 1, 1, 1, 'commerce.order.reconcile',
            ResolvedFieldPolicy::fromRules([]), dataScope: 'company', companyScopeIds: ['company'], mutation: true);
        $refund = new PreparedAuthorization(...($changes + ['permission' => 'commerce.refund.issue'] + get_object_vars($grant)));
        $pipeline = $this->createMock(AccessPipeline::class);
        $pipeline->expects(self::exactly(2))->method('prepare')->willReturnCallback(
            static fn (string $permission) => match ($permission) {
                'commerce.order.reconcile' => $grant,
                'commerce.refund.issue' => $refund,
            },
        );
        if (!$allowed) {
            $pipeline->expects(self::never())->method('execute');
            $this->expectException(DomainProblem::class);
        } else {
            $pipeline->expects(self::once())->method('execute')->with($grant, self::isInstanceOf(\Closure::class))
                ->willReturnCallback(static fn ($authorization, $work) => $work($authorization->connection));
        }
        $response = (new CommerceOperationAccess($pipeline))->handle($request, static fn () => new JsonResponse([], 201));
        self::assertSame(201, $response->getStatusCode());
    }
}
