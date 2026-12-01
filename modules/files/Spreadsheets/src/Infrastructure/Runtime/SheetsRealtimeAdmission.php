<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Spreadsheets\Infrastructure\Runtime;

use Closure;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\Spreadsheets\Application\Token\TariffEntitlementRestriction;
use FlexCrm\Modules\Spreadsheets\Domain\Command\SheetPermissionFence;
use FlexCrm\Modules\Spreadsheets\Domain\Shared\IdleTransactionPort;
use FlexCrm\Modules\Spreadsheets\Domain\Shared\SpreadsheetProblem;
use FlexCrm\Modules\Spreadsheets\Infrastructure\Persistence\Repositories\SheetProjectionBuildConnection;
use FlexCrm\Modules\Spreadsheets\Infrastructure\Persistence\Repositories\SheetProjectionDatabaseManager;
use FlexCrm\Modules\Spreadsheets\Infrastructure\Persistence\Repositories\SheetTenantTransactions;
use FlexCrm\Modules\Spreadsheets\Infrastructure\Vaulter\FilesSheetScope;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Vaulter\Configuration\DatabaseOptions;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Sheets\Data\WorkbookProblem;

/**
 * Authenticates signed Univer (:3101) owner webhooks, enforces tenant RLS frames,
 * fails closed on vaulter.sheets entitlement, and fences the 4-vector permission version
 * while preserving idle connections during append's external :3100 calculation call.
 */
final readonly class SheetsRealtimeAdmission
{
    public const string VERIFIED_REALTIME_SCOPE = self::class.'.verified_scope';

    public function __construct(
        private Container $container,
        private SheetsRoomCredentials $credentials,
        private TariffEntitlementRestriction $tariffs,
        private SheetPermissionFence $permissions,
        private SheetTenantTransactions $transactions,
        private IdleTransactionPort $idle,
        private DatabaseOptions $dbOptions,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $name = $request->route()?->getName();
        if (!is_string($name) || !str_starts_with($name, 'vaulter.sheets.realtime.owner.')) {
            return $next($request);
        }
        if ($name === 'vaulter.sheets.realtime.owner.ready') {
            return $next($request);
        }

        $this->idle->assertIdle();

        try {
            $this->assertOwnerToken($request);
            $room = $this->credentials->verify($request->bearerToken());
            $this->tariffs->requireFeature($room->scope->accountId);

            $request->attributes->set(ScopeContext::class, $room->scope);
            $request->attributes->set(self::VERIFIED_REALTIME_SCOPE, true);

            $action = (string) $request->route()?->parameter('action');
            if ($action === 'append') {
                return $this->runAppend($request, $next, $room);
            }

            return $this->transactions->run($room->scope, function () use ($request, $next, $room): Response {
                $this->assertPermissions($room);

                return $next($request);
            });
        } catch (WorkbookProblem|SpreadsheetProblem $problem) {
            $status = $problem->problem === 'STALE_PERMISSION_VERSION' ? 403 : $problem->status;

            return new JsonResponse(['code' => $problem->problem, 'detail' => $problem->detail], $status);
        } finally {
            $request->attributes->remove(self::VERIFIED_REALTIME_SCOPE);
        }
    }

    private function runAppend(Request $request, Closure $next, SheetsRoomCredential $room): Response
    {
        $this->transactions->run($room->scope, fn () => $this->assertPermissions($room));
        $build = new SheetProjectionBuildConnection(
            $room->scope,
            $this->transactions,
            fn () => $this->assertPermissions($room),
        );
        $scopedDb = new VaulterDatabase($this->dbOptions, new SheetProjectionDatabaseManager($build), $this->container);
        $this->container->forgetScopedInstances();
        $this->container->instance(VaulterDatabase::class, $scopedDb);
        try {
            return $next($request);
        } finally {
            $this->container->forgetScopedInstances();
        }
    }

    private function assertPermissions(SheetsRoomCredential $room): void
    {
        $this->permissions->assertCurrent(
            new FilesSheetScope($room->scope),
            new SheetsCallTarget(
                $room->call->ref->driveId,
                $room->call->tenant,
                $room->call->principal->id,
                $room->call->principal->type,
                $room->call->ref->nodeId,
            ),
            $room->permissions,
        );
    }

    private function assertOwnerToken(Request $request): void
    {
        $file = config('vaulter-sheets.realtime.owner_token_file');
        $raw = is_string($file) && is_readable($file) ? file_get_contents($file, length: 4097) : false;
        $key = is_string($raw) ? trim($raw) : '';
        $presented = $request->header('X-Vaulter-Sheets-Owner');
        if (strlen($key) < 32 || strlen($key) > 4096 || $presented === null || !hash_equals($key, $presented)) {
            throw new SpreadsheetProblem('owner_credential_invalid', 401);
        }
    }
}
