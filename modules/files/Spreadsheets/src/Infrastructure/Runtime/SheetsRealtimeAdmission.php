<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Spreadsheets\Infrastructure\Runtime;

use Closure;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\Spreadsheets\Application\Token\TariffEntitlementRestriction;
use FlexCrm\Modules\Spreadsheets\Domain\Command\SheetPermissionFence;
use FlexCrm\Modules\Spreadsheets\Domain\Problems\SpreadsheetsProblems;
use FlexCrm\Modules\Spreadsheets\Domain\Shared\IdleTransaction;
use FlexCrm\Modules\Spreadsheets\Infrastructure\Persistence\Repositories\SheetProjectionBuildConnection;
use FlexCrm\Modules\Spreadsheets\Infrastructure\Persistence\Repositories\SheetProjectionDatabaseManager;
use FlexCrm\Modules\Spreadsheets\Infrastructure\Persistence\Repositories\SheetTenantTransactions;
use FlexCrm\Modules\Spreadsheets\Infrastructure\Vaulter\FilesSheetScope;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use stdClass;
use Symfony\Component\HttpFoundation\Response;
use Vaulter\Configuration\DatabaseOptions;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Collaboration\Persistence\RoomWriteConflict;
use Vaulter\Drive\Exceptions\Access\PermissionDeniedException;
use Vaulter\Drive\Exceptions\Nodes\NodeNotFoundException;
use Vaulter\Sheets\Data\WorkbookCommand;
use Vaulter\Sheets\Data\WorkbookProblem;
use Vaulter\Sheets\Realtime\AppendWorkbookMutation;
use Vaulter\Sheets\Realtime\WorkbookRealtimeController;
use Vaulter\Sheets\Realtime\WorkbookRoomSession;
use Vaulter\Sheets\Runtime\StrictJson;
use Vaulter\Sheets\Runtime\WireException;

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
        private IdleTransaction $idle,
        private DatabaseOptions $dbOptions,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $name = $request->route()?->getName();
        if (!is_string($name) || !str_starts_with($name, 'vaulter.sheets.realtime.owner.')) {
            return $next($request);
        }
        $this->idle->assertIdle();
        $previousAttributes = $request->attributes->all();

        try {
            $this->assertOwnerToken($request);
            // These signed owner requests have their own scope proof. The remaining
            // hub middleware expects an authenticated browser user.
            if ($name === 'vaulter.sheets.realtime.owner.ready') {
                return $this->container->make(WorkbookRealtimeController::class)->ready($request);
            }
            $room = $this->credentials->verify($request->bearerToken());
            $this->tariffs->requireFeature($room->scope->accountId);

            $request->attributes->set(ScopeContext::class, $room->scope);
            $request->attributes->set(self::VERIFIED_REALTIME_SCOPE, true);

            $action = (string) $request->route()?->parameter('action');
            if ($action === 'append') {
                return $this->runAppend($request, $room);
            }

            return $this->transactions->run($room->scope, function () use ($request, $room, $action): Response {
                $this->assertPermissions($room);

                return $this->container->make(WorkbookRealtimeController::class)->owner($request, $action);
            });
        } catch (RoomWriteConflict $conflict) {
            return new JsonResponse(['code' => $conflict->reason], 409);
        } catch (NodeNotFoundException|PermissionDeniedException) {
            return new JsonResponse(['code' => 'resource_unavailable'], 404);
        } catch (DomainProblem $problem) {
            $code = $problem->legacyV1Code() ?? $problem->errorCode;
            $status = $code === 'STALE_PERMISSION_VERSION' ? 403 : $problem->httpStatus();

            return new JsonResponse(['code' => $code, 'detail' => $problem->context], $status);
        } catch (WorkbookProblem $problem) {
            $status = $problem->problem === 'STALE_PERMISSION_VERSION' ? 403 : $problem->status;

            return new JsonResponse(['code' => $problem->problem, 'detail' => $problem->detail], $status);
        } finally {
            foreach ([ScopeContext::class, self::VERIFIED_REALTIME_SCOPE] as $attribute) {
                $request->attributes->remove($attribute);
                if (array_key_exists($attribute, $previousAttributes)) {
                    $request->attributes->set($attribute, $previousAttributes[$attribute]);
                }
            }
        }
    }

    private function runAppend(Request $request, SheetsRoomCredential $room): Response
    {
        $bytes = $request->getContent();
        if (strlen($bytes) > 1_048_576) {
            throw SpreadsheetsProblems::fromCode('limit_exceeded', 413);
        }
        try {
            $body = StrictJson::decode($bytes);
        } catch (WireException) {
            throw SpreadsheetsProblems::fromCode('invalid_command', 422);
        }
        if (!$body instanceof stdClass || !is_string($body->room ?? null)
            || !is_string($body->owner_id ?? null) || !Str::isUuid($body->owner_id)
            || !is_int($body->owner_fence ?? null) || $body->owner_fence < 1 || $body->owner_fence > 9_007_199_254_740_991
            || !is_int($body->base_seq ?? null) || $body->base_seq < 0 || $body->base_seq > 9_007_199_254_740_991
            || !($body->intent ?? null) instanceof stdClass || (isset($body->if_match) && !is_string($body->if_match))) {
            throw SpreadsheetsProblems::fromCode('invalid_command', 422);
        }
        if ($body->room !== $room->call->room) {
            throw SpreadsheetsProblems::fromCode('room_credential_invalid', 401);
        }
        $command = WorkbookCommand::fromWire($body->intent, $body->if_match ?? null);
        $context = $this->transactions->run($room->scope, function () use ($room) {
            $this->assertPermissions($room);

            return $this->container->make(WorkbookRoomSession::class)->context($room->call);
        });
        $build = new SheetProjectionBuildConnection(
            $room->scope,
            $this->transactions,
            fn () => $this->assertPermissions($room),
        );
        $scopedDb = new VaulterDatabase($this->dbOptions, new SheetProjectionDatabaseManager($build), $this->container);
        $append = $this->container->make(AppendWorkbookMutation::class, ['database' => $scopedDb]);
        $receipt = $append->execute(
            $context, $room->call->ref->nodeId, $body->owner_id, $body->owner_fence, $body->base_seq, $command, $room->call,
        );

        return new JsonResponse($receipt, headers: ['Cache-Control' => 'no-store']);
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
            throw SpreadsheetsProblems::fromCode('owner_credential_invalid', 401);
        }
    }
}
