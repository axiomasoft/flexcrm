<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Infrastructure;

use Closure;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\OrgStructure\Contracts\AccessProofContract;
use FlexCrm\Modules\OrgStructure\Contracts\VerticalSlotReader;
use FlexCrm\Modules\VerticalHost\Domain\VerticalLifecyclePhase;
use FlexCrm\Modules\VerticalHost\Presentation\Http\Resources\VerticalProblem;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final readonly class VerticalSlotTariffMiddleware
{
    public function __construct(
        private VerticalSlotReader $slots,
        private VerticalRegistry $registry,
        private VerticalLifecycleStore $store,
    ) {}

    public function exemptsSuperAdmin(): bool
    {
        return false;
    }

    public function handle(Request $request, Closure $next, string $slug): Response
    {
        $descriptor = $this->registry->get($slug);
        $proof = $request->attributes->get(AccessProofContract::REQUEST_ATTRIBUTE);
        if ($descriptor === null || !$proof instanceof AccessProofContract) {
            return VerticalProblem::response(403, 'vertical_access_denied');
        }

        try {
            $module = $descriptor->moduleName ?? throw new \LogicException('Vertical descriptor is not compiled.');
            $phase = $this->store->run(fn () => $this->store->phase($module));
            $write = !$request->isMethodSafe();
            $problem = $phase->accessProblem($write);
            if ($problem !== null) {
                return VerticalProblem::response(...$problem);
            }
            $slot = $this->slots->verticalSlotState($proof->accountId(), $descriptor->slot, $write, $proof->policyEpoch());
            $problem = self::slotProblem($phase, $slot, $write);

            return $problem === null ? $next($request) : VerticalProblem::response(...$problem);
        } catch (WireError $error) {
            return VerticalProblem::response($error->status, $error->errorCode);
        }
    }

    /** @return array{int, string}|null */
    public static function slotProblem(VerticalLifecyclePhase $phase, ?string $slot, bool $write): ?array
    {
        return $phase->accessProblem($write) ?? match ($slot) {
            'active' => null,
            'grace' => $write ? [402, 'vertical_payment_required'] : null,
            default => [403, 'tariff_slot_disabled'],
        };
    }
}
