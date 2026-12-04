<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Presentation\Http\Middleware;

use Closure;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\DocumentVault\Domain\Problems\DocumentVaultProblems;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Sdk\ValueObjects\UuidV7;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Control-Plane & Data-Plane middleware verifying verified {@see ScopeContext} + actor binding (`S11`).
 */
final class EnsureScopeContext
{
    public function handle(Request $request, Closure $next): Response
    {
        self::resolve($request);

        return $next($request);
    }

    /**
     * @return array{ScopeContext, Authorizable&Authenticatable}
     */
    public static function resolve(Request $request): array
    {
        $scope = $request->attributes->get(ScopeContext::class);
        $actor = $request->user();

        if (! $scope instanceof ScopeContext
            || ! $actor instanceof Authorizable
            || ! $actor instanceof Authenticatable
            || $scope->scopeMode->isSystem()
            || $scope->actorId === null
            || $scope->activeRoleId === null
            || ! hash_equals(strtolower((string) $actor->getAuthIdentifier()), strtolower($scope->actorId))) {
            throw DocumentVaultProblems::fromCode(
                'scope_required',
                403,
                detail: 'A verified Files company scope and matching actor are required.',
            );
        }

        return [$scope, $actor];
    }

    /**
     * Builds a fail-closed {@see OperationContext} from verified request scope, AppSeat slots,
     * traceparent, and operation ID without hardcoded dummy defaults (`S11`).
     */
    #[\NoDiscard]
    public static function toOperationContext(Request $request, string $requiredSlot = 'plan:base'): OperationContext
    {
        [$scope] = self::resolve($request);
        EnforceAppSeat::assertAuthorized($request, $requiredSlot);

        if ($scope->scopeId === null || $scope->actorId === null) {
            throw DocumentVaultProblems::fromCode(
                'scope_required',
                403,
                detail: 'Verified active company scopeId and actorId are required.',
            );
        }

        $rawSlots = $request->attributes->get(EnforceAppSeat::ATTR_LICENSED_SLOTS);
        if (! is_array($rawSlots) || $rawSlots === []) {
            throw DocumentVaultProblems::fromCode('entitlement_required', 402, detail: 'Verified licensedAppSlots are required.');
        }
        $slots = [];
        foreach ($rawSlots as $slot) {
            if (! is_string($slot) || $slot === '') {
                throw DocumentVaultProblems::fromCode('entitlement_required', 402, detail: 'Invalid licensed slot entry.');
            }
            $slots[] = $slot;
        }

        $policyEpoch = $request->attributes->get('flexcrm.policy_epoch', 1);
        if (! is_int($policyEpoch) || $policyEpoch < 0) {
            throw DocumentVaultProblems::fromCode('scope_required', 403, detail: 'Invalid policyEpoch attribute.');
        }

        $operationIdAttr = $request->attributes->get('flexcrm.operation_id') ?? $request->headers->get('FlexCrm-Operation-Id');
        if ($operationIdAttr instanceof UuidV7) {
            $operationId = $operationIdAttr;
        } elseif (is_string($operationIdAttr) && $operationIdAttr !== '') {
            $operationId = UuidV7::fromString(strtolower($operationIdAttr));
        } else {
            $operationId = self::mintUuidV7();
        }

        $traceparentHeader = $request->headers->get('traceparent');
        $traceparent = is_string($traceparentHeader)
            && preg_match('/^00-(?!0{32})[0-9a-f]{32}-(?!0{16})[0-9a-f]{16}-[0-9a-f]{2}$/D', $traceparentHeader) === 1
            ? $traceparentHeader
            : '00-'.bin2hex(random_bytes(16)).'-'.bin2hex(random_bytes(8)).'-01';

        return new OperationContext(
            accountId: UuidV7::fromString(strtolower($scope->accountId)),
            activeCompanyId: UuidV7::fromString(strtolower($scope->scopeId)),
            companyMode: $scope->scopeMode->value,
            visibleCompanyIds: $scope->visibleScopeIds !== [] ? $scope->visibleScopeIds : [strtolower($scope->scopeId)],
            actorUserId: UuidV7::fromString(strtolower($scope->actorId)),
            activeRoleId: $scope->activeRoleId !== null ? UuidV7::fromString(strtolower($scope->activeRoleId)) : null,
            orgScopeLtree: null,
            licensedAppSlots: $slots,
            policyEpoch: $policyEpoch,
            operationId: $operationId,
            idempotencyKey: null,
            traceparent: $traceparent,
            deadlineMonotonicNs: (int) hrtime(true) + 30_000_000_000,
            channel: 'rest',
        );
    }

    private static function mintUuidV7(): UuidV7
    {
        $ms = (int) (microtime(true) * 1000);
        $bytes = random_bytes(16);
        $bytes[0] = chr(($ms >> 40) & 0xff);
        $bytes[1] = chr(($ms >> 32) & 0xff);
        $bytes[2] = chr(($ms >> 24) & 0xff);
        $bytes[3] = chr(($ms >> 16) & 0xff);
        $bytes[4] = chr(($ms >> 8) & 0xff);
        $bytes[5] = chr($ms & 0xff);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x70);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);

        return UuidV7::fromString(vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4)));
    }
}
