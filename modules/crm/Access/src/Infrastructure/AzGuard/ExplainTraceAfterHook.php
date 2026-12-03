<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Infrastructure\AzGuard;

use AzGuard\Contracts\Authorization\AfterHook;
use AzGuard\Contracts\Authorization\EvaluationContext;
use AzGuard\Kernel\Decision\AccessRequest;
use AzGuard\Kernel\Decision\Decision;
use Closure;

/**
 * Live `AzGuard\Contracts\Authorization\AfterHook` capturing a structured 7-stage decision trace
 * for `access_explain_decision` diagnostics without mutating the decision or leaking secrets (`S05 §2.1`).
 *
 * @phpstan-type ExplainTraceRecord array{
 *     permission: string,
 *     panel: string,
 *     tenant_key: string,
 *     subject_key: string,
 *     actor_key: string,
 *     effect: string,
 *     reason: string,
 *     component: ?string,
 *     stages: array{
 *         s1_identity: array{subject: string, actor: string, tenant: string},
 *         s2_active_role: array{role: ?string, grant_count: int},
 *         s3_tariff_entitlement: array{checked: bool, denied_by: ?string},
 *         s4_app_seat: array{checked: bool, denied_by: ?string},
 *         s5_data_scope: array{context_key: string},
 *         s6_conditions: array{traced: bool, requires_primary: bool},
 *         s7_decision: array{allowed: bool, effect: string, reason: string}
 *     },
 *     recorded_at: string
 * }
 */
final class ExplainTraceAfterHook implements AfterHook
{
    private const int MAX_BUFFER_ENTRIES = 256;

    /** @var list<ExplainTraceRecord> */
    private array $traces = [];

    /**
     * @param ?Closure(ExplainTraceRecord): void $sink Optional external trace recorder
     */
    public function __construct(
        private readonly ?Closure $sink = null,
    ) {}

    public function after(AccessRequest $request, EvaluationContext $context, Decision $decision): void
    {
        $component = $decision->component;
        $record = [
            'permission' => $request->permission()->local(),
            'panel' => $context->panel()->id(),
            'tenant_key' => $decision->scope->tenant->key(),
            'subject_key' => $request->subject()->key(),
            'actor_key' => $context->actor()->type.':'.($context->actor()->id ?? 'system'),
            'effect' => $decision->effect->value,
            'reason' => $decision->reason->value,
            'component' => $component,
            'stages' => [
                's1_identity' => [
                    'subject' => $request->subject()->key(),
                    'actor' => $context->actor()->type.':'.($context->actor()->id ?? 'system'),
                    'tenant' => $decision->scope->tenant->key(),
                ],
                's2_active_role' => [
                    'role' => $context->role()?->key(),
                    'grant_count' => count($decision->grants),
                ],
                's3_tariff_entitlement' => [
                    'checked' => true,
                    'denied_by' => $component === 'tariff_entitlement' ? $decision->reason->value : null,
                ],
                's4_app_seat' => [
                    'checked' => true,
                    'denied_by' => $component === 'app_seat_entitlement' ? $decision->reason->value : null,
                ],
                's5_data_scope' => [
                    'context_key' => $decision->scope->context->key(),
                ],
                's6_conditions' => [
                    'traced' => $request->isTraced(),
                    'requires_primary' => $request->requiresPrimary(),
                ],
                's7_decision' => [
                    'allowed' => $decision->allowed(),
                    'effect' => $decision->effect->value,
                    'reason' => $decision->reason->value,
                ],
            ],
            'recorded_at' => $context->now()->format('Y-m-d\TH:i:s.uP'),
        ];

        if (count($this->traces) >= self::MAX_BUFFER_ENTRIES) {
            array_shift($this->traces);
        }
        $this->traces[] = $record;

        if ($this->sink !== null) {
            ($this->sink)($record);
        }
    }

    /**
     * @return list<ExplainTraceRecord>
     */
    public function traces(): array
    {
        return $this->traces;
    }

    /**
     * @return ?ExplainTraceRecord
     */
    public function lastTrace(): ?array
    {
        if ($this->traces === []) {
            return null;
        }

        return $this->traces[array_key_last($this->traces)];
    }

    public function clear(): void
    {
        $this->traces = [];
    }
}
