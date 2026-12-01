<?php

declare(strict_types=1);

namespace FlexCrm\Modules\KnowledgeRag\Domain;

use stdClass;

final class SourceAccess
{
    /** @return array{string, string}|null */
    public static function crmRule(stdClass $candidate): ?array
    {
        return match ([$candidate->source_system, $candidate->source_entity_type]) {
            ['crm', 'deal'], ['crm', 'crm_deal'] => ['crm_deal', 'crm.deal.view'],
            ['crm', 'lead'], ['crm', 'crm_lead'] => ['crm_lead', 'crm.lead.view'],
            ['tsk', 'task'], ['tsk', 'tsk_task'] => ['tsk_task', 'tsk.task.view'],
            default => null,
        };
    }
}
