<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Infrastructure\Metering;

use FlexChassis\Wire\Signing\WireContext;
use Illuminate\Database\ConnectionInterface;
use RuntimeException;

final readonly class PostgresDispatchGuardRepository implements DispatchGuardStore
{
    private const TABLE = 'ai.ai_llm_dispatch_guards';

    public function __construct(private TenantMeteringDatabase $database) {}

    public function prepare(WireContext $context, string $run, string $record, string $reservation, string $attempt): void
    {
        $this->database->run($context, function (ConnectionInterface $db) use ($context, $run, $record, $reservation, $attempt): void {
            $db->table(self::TABLE)->insertOrIgnore([
                'company_id' => $context->companyId, 'run_id' => $run, 'cllm_metering_record_id' => $record,
                'tariffler_reservation_id' => $reservation, 'attempt_key' => $attempt, 'dispatch_state' => 'authorized',
            ]);
            if (!$this->guard($db, $context, $reservation, $attempt)->where('run_id', $run)
                ->where('cllm_metering_record_id', $record)->exists()) {
                throw new RuntimeException('The attempt is bound to another dispatch guard.');
            }
        });
    }

    public function acquire(WireContext $context, string $reservation, string $attempt): bool
    {
        return $this->database->run($context, fn (ConnectionInterface $db): bool =>
            $this->guard($db, $context, $reservation, $attempt)->where('dispatch_state', 'authorized')
                ->update(['dispatch_state' => 'dispatching', 'updated_at' => $db->raw('clock_timestamp()')]) === 1);
    }

    public function mark(WireContext $context, string $reservation, string $attempt, string $state, ?string $job = null): void
    {
        $from = match ($state) {
            'denied' => ['authorized', 'denied'],
            'aborted_replayed' => ['authorized', 'denied', 'aborted_replayed'],
            'unknown' => ['dispatching', 'unknown'],
            'settled' => ['dispatching', 'unknown', 'aborted_replayed'],
            default => throw new RuntimeException('Invalid dispatch guard transition.'),
        };
        $this->database->run($context, function (ConnectionInterface $db) use ($context, $reservation, $attempt, $from, $state, $job): void {
            if ($state === 'aborted_replayed') {
                $this->guard($db, $context, $reservation, $attempt)->update(['last_replayed_at' => $db->raw('clock_timestamp()')]);
            }
            $values = ['dispatch_state' => $state, 'updated_at' => $db->raw('clock_timestamp()')];
            if ($job !== null) {
                $values['provider_job_id'] = $job;
            }
            $this->guard($db, $context, $reservation, $attempt)->whereIn('dispatch_state', $from)->update($values);
        });
    }

    private function guard(ConnectionInterface $db, WireContext $context, string $reservation, string $attempt): \Illuminate\Database\Query\Builder
    {
        return $db->table(self::TABLE)->where('company_id', $context->companyId)
            ->where('tariffler_reservation_id', $reservation)->where('attempt_key', $attempt);
    }
}
