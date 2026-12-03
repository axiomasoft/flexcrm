<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Infrastructure;

use Closure;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Runtime\Http\ProblemProjector;
use FlexChassis\Runtime\Http\ProblemProjectorConfig;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\Organization\Contracts\AccessProof;
use FlexCrm\Modules\Organization\Contracts\VerticalSlotReader;
use FlexCrm\Modules\VerticalHost\Domain\Problems\VerticalHostProblems;
use FlexCrm\Modules\VerticalHost\Domain\VerticalLifecyclePhase;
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
        $proof = $request->attributes->get(AccessProof::REQUEST_ATTRIBUTE);
        if ($descriptor === null || !$proof instanceof AccessProof) {
            return self::project($request, VerticalHostProblems::fromCode('vertical_access_denied', 403));
        }

        try {
            $module = $descriptor->moduleName ?? throw new \LogicException('Vertical descriptor is not compiled.');
            $phase = $this->store->run(fn () => $this->store->phase($module));
            $write = !$request->isMethodSafe();
            $problem = $phase->accessProblem($write);
            if ($problem !== null) {
                return self::project($request, VerticalHostProblems::fromCode($problem[1], $problem[0]));
            }
            $slot = $this->slots->verticalSlotState($proof->accountId(), $descriptor->slot, $write, $proof->policyEpoch());
            $problem = self::slotProblem($phase, $slot, $write);

            return $problem === null ? $next($request) : self::project($request, VerticalHostProblems::fromCode($problem[1], $problem[0]));
        } catch (WireError $error) {
            return self::project($request, VerticalHostProblems::fromCode($error->errorCode, $error->status));
        }
    }

    private static function project(Request $request, DomainProblem $problem): Response
    {
        $trace = $request->headers->get('traceparent');
        $traceId = is_string($trace) && preg_match('/\A00-([a-f0-9]{32})-[a-f0-9]{16}-[a-f0-9]{2}\z/', $trace, $m) === 1
            ? $m[1]
            : bin2hex(random_bytes(16));

        return (new ProblemProjector(new ProblemProjectorConfig(errorUrnPrefix: 'urn:flexcrm:error:')))
            ->toRestResponse($problem, $traceId, $request->getPathInfo());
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
