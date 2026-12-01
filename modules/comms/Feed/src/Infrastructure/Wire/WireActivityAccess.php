<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Infrastructure\Wire;

use FlexChassis\Wire\WireOperation;
use FlexChassis\Wire\WireOutcome;
use FlexCrm\Modules\Feed\Application\Ports\FeedActivityAccess;
use FlexCrm\Modules\Feed\Domain\FeedAccess;
use Ramsey\Uuid\Uuid;

final readonly class WireActivityAccess implements FeedActivityAccess
{
    public function __construct(private FeedWireClient $wire) {}

    public function filter(FeedAccess $access, array $entries): array
    {
        $allowed = $crmChecks = $vaulterEntries = [];
        foreach ($entries as $entry) {
            $id = $entry['id'];
            if ($entry['source_domain'] === 'social') {
                $allowed[$id] = true;
                continue;
            }
            // The outgoing proof binds the active company, so holding-visible rows need their own proof.
            if ($entry['company_id'] !== $access->scope->scopeId) {
                continue;
            }
            if ($entry['source_domain'] === 'vaulter' && $entry['entity_type'] === 'document') {
                $vaulterEntries[$entry['entity_id']][] = $id;
                continue;
            }
            $crm = match ([$entry['source_domain'], $entry['entity_type']]) {
                ['crm', 'deal'] => ['crm_deal', 'crm.deal.view'],
                ['crm', 'task'] => ['tsk_task', 'tsk.task.view'],
                default => null,
            };
            if ($crm !== null) {
                $crmChecks[] = [
                    'ref_id' => $id,
                    'capability' => $crm[1],
                    'resource_type' => $crm[0],
                    'resource_id' => $entry['entity_id'],
                ];
            }
        }

        $allowed += $this->evaluateCrm($access, $crmChecks);
        $allowed += $this->evaluateFiles($access, $vaulterEntries);

        return array_values(array_filter($entries, static fn (array $entry): bool => isset($allowed[$entry['id']])));
    }

    /** @param list<array<string,string>> $checks
     * @return array<string,bool> */
    private function evaluateCrm(FeedAccess $access, array $checks): array
    {
        $allowed = [];
        $op = new WireOperation('crm.access.check_batch', 'POST', '/internal/v1/access/check_batch', mutation: false);
        foreach (array_chunk($checks, 200) as $batch) {
            try {
                $receipt = $this->wire->call($access, 'crm', $op, Uuid::uuid7()->toString(), null, ['checks' => $batch]);
                $results = $receipt->outcome === WireOutcome::Applied ? ($receipt->data->results ?? null) : null;
                if ($results instanceof \stdClass) {
                    foreach ($batch as ['ref_id' => $id]) {
                        if (($results->{$id}->allowed ?? null) === true) {
                            $allowed[$id] = true;
                        }
                    }
                }
            } catch (\RuntimeException | \InvalidArgumentException) {
                continue;
            }
        }

        return $allowed;
    }

    /** @param array<string,list<string>> $nodeEntries
     * @return array<string,bool> */
    private function evaluateFiles(FeedAccess $access, array $nodeEntries): array
    {
        $allowed = [];
        $op = new WireOperation('files.acl.evaluate_batch', 'POST', '/internal/v1/files/acl/evaluate-batch', mutation: false);
        foreach (array_chunk(array_keys($nodeEntries), 200) as $nodeIds) {
            try {
                $receipt = $this->wire->call($access, 'files', $op, Uuid::uuid7()->toString(), null, [
                    'node_ids' => $nodeIds,
                    'ability' => 'view',
                ]);
                $allowedIds = $receipt->outcome === WireOutcome::Applied ? ($receipt->data->allowed_ids ?? null) : null;
                if (is_array($allowedIds)) {
                    foreach ($allowedIds as $nodeId) {
                        if (is_string($nodeId)) {
                            foreach ($nodeEntries[$nodeId] ?? [] as $entryId) {
                                $allowed[$entryId] = true;
                            }
                        }
                    }
                }
            } catch (\RuntimeException | \InvalidArgumentException) {
                continue;
            }
        }

        return $allowed;
    }
}
