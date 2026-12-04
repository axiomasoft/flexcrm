<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Presentation\Http\Middleware;

use Closure;
use FlexCrm\Modules\DocumentVault\Domain\Problems\DocumentVaultProblems;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Control-Plane middleware verifying active `AppSeat` / `EntitlementSnapshot v2` (`E6.4`/`E6.6`, `CF-12`).
 */
final class EnforceAppSeat
{
    public const string ATTR_LICENSED_SLOTS = 'flexcrm.licensed_app_slots';
    public const string ATTR_SEAT_ACTIVE = 'flexcrm.app_seat_active';

    public function handle(Request $request, Closure $next, string $requiredSlot = 'plan:base'): Response
    {
        self::assertAuthorized($request, $requiredSlot);

        return $next($request);
    }

    public static function assertAuthorized(Request $request, string $requiredSlot = 'plan:base'): void
    {
        $seatActive = $request->attributes->get(self::ATTR_SEAT_ACTIVE);
        $slots = $request->attributes->get(self::ATTR_LICENSED_SLOTS);

        if ($seatActive !== true) {
            throw DocumentVaultProblems::fromCode(
                'app_seat_required',
                403,
                detail: 'An active Files AppSeat assignment is required.',
            );
        }

        if (! is_array($slots) || ! in_array($requiredSlot, $slots, true)) {
            throw DocumentVaultProblems::fromCode(
                'entitlement_required',
                402,
                detail: sprintf('Required entitlement slot "%s" is not active.', $requiredSlot),
            );
        }
    }
}
