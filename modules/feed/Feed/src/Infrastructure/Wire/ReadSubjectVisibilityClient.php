<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Infrastructure\Wire;

use FlexChassis\Wire\{WireOperation, WireOutcome};
use FlexCrm\Modules\Feed\Domain\FeedAccess;
use Ramsey\Uuid\Uuid;
use RuntimeException;

/**
 * Read-only Wire client to CRM for checking subject availability and existence
 * via /internal/v1/access/check_batch and /internal/v1/entities/exists-batch.
 * Never leaks private titles; returns only availability and route.
 */
final readonly class ReadSubjectVisibilityClient
{
    public const string CHECK_BATCH_OP = 'crm.access.check_batch';
    public const string CHECK_BATCH_PATH = '/internal/v1/access/check_batch';
    public const string EXISTS_BATCH_OP = 'crm.entities.exists_batch';
    public const string EXISTS_BATCH_PATH = '/internal/v1/entities/exists-batch';

    public function __construct(private FeedWireClient $wire) {}

    /**
     * @param list<array{subject_company_id:string,subject_type:string,subject_id:string}> $subjects
     * @return array<string,array{allowed:bool,exists:bool,route:?string}>
     */
    public function checkBatch(FeedAccess $access, array $subjects): array
    {
        $checks = [];
        $existsRefs = [];
        $metaByKey = [];

        foreach ($subjects as $subject) {
            $type = $subject['subject_type'];
            $id = $subject['subject_id'];
            $key = $type.':'.$id;

            // Outgoing wire proof binds the active company.
            if ($subject['subject_company_id'] !== $access->scope->scopeId) {
                $metaByKey[$key] = ['allowed' => false, 'exists' => false, 'route' => null];
                continue;
            }

            $mapping = match ($type) {
                'task' => ['tsk_task', 'tsk.task.view', '/work/tasks/'.$id],
                'event' => ['cal_event', 'cal.event.view', '/work/calendar/events/'.$id],
                'deal' => ['crm_deal', 'crm.deal.view', '/work/crm/deals/'.$id],
                default => null,
            };
            if ($mapping === null) {
                continue;
            }

            $metaByKey[$key] = ['allowed' => false, 'exists' => false, 'route' => $mapping[2]];
            $checks[] = [
                'ref_id' => $key,
                'capability' => $mapping[1],
                'resource_type' => $mapping[0],
                'resource_id' => $id,
            ];
            $existsRefs[] = [
                'ref_id' => $key,
                'entity_type' => $mapping[0],
                'entity_id' => $id,
            ];
        }

        if ($checks === []) {
            return $metaByKey;
        }

        $allowedKeys = $this->callAccessCheckBatch($access, $checks);
        $existingKeys = $this->callExistsBatch($access, $existsRefs);

        foreach ($metaByKey as $key => $info) {
            $allowed = ($allowedKeys[$key] ?? false) && ($existingKeys[$key] ?? false);
            $metaByKey[$key] = [
                'allowed' => $allowed,
                'exists' => $existingKeys[$key] ?? false,
                'route' => $allowed ? $info['route'] : null,
            ];
        }

        return $metaByKey;
    }

    /**
     * @param list<array<string,string>> $checks
     * @return array<string,bool>
     */
    private function callAccessCheckBatch(FeedAccess $access, array $checks): array
    {
        $allowed = [];
        $op = new WireOperation(self::CHECK_BATCH_OP, 'POST', self::CHECK_BATCH_PATH, mutation: false);
        foreach (array_chunk($checks, 200) as $batch) {
            try {
                $result = $this->wire->call($access, 'crm', $op, Uuid::uuid7()->toString(), null, ['checks' => $batch]);
                $results = $result->outcome === WireOutcome::Applied ? ($result->data->results ?? null) : null;
                if ($results instanceof \stdClass) {
                    foreach ($batch as ['ref_id' => $refId]) {
                        if (($results->{$refId}->allowed ?? null) === true) {
                            $allowed[$refId] = true;
                        }
                    }
                }
            } catch (RuntimeException | \InvalidArgumentException) {
                continue;
            }
        }

        return $allowed;
    }

    /**
     * @param list<array<string,string>> $refs
     * @return array<string,bool>
     */
    private function callExistsBatch(FeedAccess $access, array $refs): array
    {
        $existing = [];
        $op = new WireOperation(self::EXISTS_BATCH_OP, 'POST', self::EXISTS_BATCH_PATH, mutation: false);
        foreach (array_chunk($refs, 200) as $batch) {
            try {
                $result = $this->wire->call($access, 'crm', $op, Uuid::uuid7()->toString(), null, ['refs' => $batch]);
                $results = $result->outcome === WireOutcome::Applied ? ($result->data->results ?? null) : null;
                if ($results instanceof \stdClass) {
                    foreach ($batch as ['ref_id' => $refId]) {
                        if (($results->{$refId}->exists ?? null) === true) {
                            $existing[$refId] = true;
                        }
                    }
                }
            } catch (RuntimeException | \InvalidArgumentException) {
                continue;
            }
        }

        return $existing;
    }
}
