<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Spreadsheets\Infrastructure\Runtime;

use Closure;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\Spreadsheets\Application\Token\TariffEntitlementRestriction;
use FlexCrm\Modules\Spreadsheets\Domain\Problems\SpreadsheetsProblems;
use FlexCrm\Modules\Spreadsheets\Domain\Shared\IdleTransaction;
use FlexCrm\Modules\Spreadsheets\Infrastructure\Persistence\Repositories\SheetTenantTransactions;
use FlexCrm\Modules\Spreadsheets\Infrastructure\Persistence\SheetScopeContext;
use Illuminate\Database\Connection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Vaulter\Sheets\Data\WorkbookProblem;

final readonly class RequireSheetsEntitlement
{
    public function __construct(
        private TariffEntitlementRestriction $tariffs,
        private IdleTransaction $transactions,
        private ?SheetTenantTransactions $tenantTransactions = null,
        private ?SheetsRoomCredentials $credentials = null,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $name = $request->route()?->getName();
        if (!is_string($name) || !str_starts_with($name, 'vaulter.sheets.')) {
            return $next($request);
        }
        $this->transactions->assertIdle();
        try {
            $scope = SheetScopeContext::resolve($request);
            $this->tariffs->requireFeature($scope->accountId);
            if ($name === 'vaulter.sheets.v1.commit') {
                throw SpreadsheetsProblems::fromCode('use_fenced_commands_route', 409);
            }
            if (($name === 'vaulter.sheets.realtime.session' || $name === 'vaulter.sheets.realtime.profile')
                && $this->tenantTransactions !== null) {
                return $this->handleRealtimeRoute($request, $next, $scope, $name === 'vaulter.sheets.realtime.session');
            }

            return $next($request);
        } catch (DomainProblem $problem) {
            return new JsonResponse(['code' => $problem->legacyV1Code() ?? $problem->errorCode, 'detail' => $problem->context], $problem->httpStatus());
        } catch (WorkbookProblem $problem) {
            return new JsonResponse(['code' => $problem->problem, 'detail' => $problem->detail], $problem->status);
        }
    }

    private function handleRealtimeRoute(Request $request, Closure $next, ScopeContext $scope, bool $issueSession): Response
    {
        $response = $this->tenantTransactions?->run($scope, static function (Connection $db) use ($next, $request, $issueSession): Response {
            if ($issueSession && $db->getDriverName() === 'pgsql') {
                $db->selectOne('SELECT files.collab_register_tariff_company()', [], false);
            }

            return $next($request);
        });
        if ($issueSession && $this->credentials !== null && $response instanceof JsonResponse && $response->getStatusCode() < 300) {
            $data = $response->getData(true);
            if (is_string($data['data']['token'] ?? null)) {
                $data['data']['token'] = $this->credentials->bindScope($data['data']['token'], $scope);
                $response->setData($data);
            }
        }

        return $response ?? $next($request);
    }
}
