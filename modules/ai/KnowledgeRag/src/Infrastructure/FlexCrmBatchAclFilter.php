<?php

declare(strict_types=1);

namespace FlexCrm\Modules\KnowledgeRag\Infrastructure;

use FlexChassis\Wire\{WireOperation, WireOutcome};
use FlexCrm\Modules\KnowledgeRag\Application\BatchAcl;
use FlexCrm\Modules\KnowledgeRag\Domain\SourceAccess;
use FlexCrm\Modules\KnowledgeRag\Infrastructure\Database\FilesAclFence;
use FlexCrm\Modules\McpHub\Contracts\McpCallContext;
use FlexCrm\Modules\McpHub\Infrastructure\Wire\McpWireClient;
use RuntimeException;
use stdClass;

final readonly class FlexCrmBatchAclFilter implements BatchAcl
{
    public function __construct(private McpWireClient $wire, private FilesAclFence $fence) {}

    public function decide(McpCallContext $context, array $candidates): array
    {
        $files = $crm = $decisions = [];
        foreach ($candidates as $candidate) {
            if ($candidate->source_system === 'vaulter') {
                $files[$candidate->source_entity_id][] = $candidate->chunk_id;
                continue;
            }
            $rule = SourceAccess::crmRule($candidate);
            if ($rule !== null) {
                $ref = $candidate->binding_id;
                $crm[$ref] = ['ref_id' => $ref, 'resource_type' => $rule[0], 'capability' => $rule[1],
                    'resource_id' => $candidate->source_entity_id];
            }
        }

        if ($files !== []) {
            try {
                $result = $this->wire->call($context, 'files',
                    new WireOperation('files.acl.evaluate_batch', 'POST', '/internal/v1/files/acl/evaluate-batch', mutation: false),
                    (object) ['ability' => 'view', 'node_ids' => array_keys($files)]);
                $allowed = $result->data->allowed_ids ?? null;
                $lsn = $result->data->acl_lsn ?? null;
                if ($result->outcome === WireOutcome::Applied && is_array($allowed)
                    && $this->fence->reached($context, $lsn)) {
                    foreach ($files as $node => $chunks) {
                        foreach ($chunks as $chunk) {
                            $decisions[$chunk] = in_array($node, $allowed, true);
                        }
                    }
                }
            } catch (RuntimeException) {
                // An unavailable authority grants nothing.
            }
        }
        if ($crm !== []) {
            try {
                $result = $this->wire->call($context, 'crm',
                    new WireOperation('crm.access.check_batch', 'POST', '/internal/v1/access/check_batch', mutation: false),
                    (object) ['checks' => array_values($crm)]);
                $results = $result->data->results ?? null;
                if ($result->outcome === WireOutcome::Applied && $results instanceof stdClass
                    && ($result->data->access_epoch ?? null) === $context->principal->identity->accessEpoch) {
                    foreach ($candidates as $candidate) {
                        $ref = $candidate->binding_id;
                        if (isset($crm[$ref]) && is_bool($results->{$ref}->allowed ?? null)) {
                            $decisions[$candidate->chunk_id] = $results->{$ref}->allowed;
                        }
                    }
                }
            } catch (RuntimeException) {
                // An unavailable authority grants nothing.
            }
        }

        return $decisions;
    }
}
