<?php

declare(strict_types=1);

namespace FlexCrm\Tests\Crm\Contract;

use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexCrm\Modules\Sales\Presentation\Mcp\CrmToolPermissions;
use InvalidArgumentException;
use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;

require_once dirname(__DIR__, 4).'/packages/runtime/src/bootstrap.php';
require_once dirname(__DIR__, 4).'/modules/crm/Sales/src/Presentation/Mcp/CrmToolPermissions.php';

final class CrmCoreMcpDescriptorLintTest extends TestCase
{
    private const ROOT = __DIR__.'/../../../..';

    private const CATALOG = [
        'sales_search_entities' => ['read', 'sales.entity.view', null],
        'sales_get_entity_summary' => ['read', 'sales.entity.view', null],
        'sales_get_timeline' => ['read', 'sales.entity.view', null],
        'sales_check_duplicates' => ['read', 'sales.entity.view', null],
        'sales_get_analytics' => ['read', 'sales.deal.view', null],
        'sales_create_request' => ['mutate_reversible', 'sales.request.create', 'mcp.write.enabled'],
        'sales_append_timeline_note' => ['mutate_reversible', 'sales.entity.edit', 'mcp.write.enabled'],
        'sales_create_activity' => ['mutate_reversible', 'sales.entity.edit', 'mcp.write.enabled'],
        'sales_convert_request' => ['mutate_irreversible', 'sales.request.edit', 'mcp.write.enabled'],
        'sales_convert_lead' => ['mutate_irreversible', 'sales.lead.edit', 'mcp.write.enabled'],
        'sales_move_deal_stage' => ['mutate_irreversible', 'sales.deal.move_stage', 'mcp.write.enabled'],
        'sales_update_deal_items' => ['mutate_irreversible', 'sales.deal.edit', 'mcp.write.enabled'],
        'sales_attach_quote_items' => ['mutate_irreversible', 'sales.deal.edit', 'mcp.write.enabled'],
        'sales_merge_entities' => ['mutate_irreversible', 'sales.entity.delete', 'mcp.write.enabled'],
        'sales_claim_conversation' => ['mutate_reversible', 'sales.conversation.edit', 'mcp.write.enabled'],
        'tasks_search_tasks' => ['read', 'tasks.task.view', null],
        'tasks_get_task' => ['read', 'tasks.task.view', null],
        'tasks_create_task' => ['mutate_reversible', 'tasks.task.create', 'mcp.write.enabled'],
        'tasks_create_from_template' => ['mutate_reversible', 'tasks.task.create', 'mcp.write.enabled'],
        'tasks_toggle_checklist_item' => ['mutate_reversible', 'tasks.task.edit', 'mcp.write.enabled'],
        'tasks_submit_task' => ['mutate_irreversible', 'tasks.task.edit', 'mcp.write.enabled'],
        'tasks_accept_task' => ['mutate_irreversible', 'tasks.task.accept', 'mcp.write.enabled'],
        'tasks_reject_task' => ['mutate_irreversible', 'tasks.task.accept', 'mcp.write.enabled'],
        'tasks_link_dependency' => ['mutate_reversible', 'tasks.task.edit', 'tasks.recurrence_dependencies_kpi'],
        'workflows_list_pending_approvals' => ['read', 'workflows.approval.view', 'tasks.approvals'],
        'workflows_create_draft_from_prompt' => ['mutate_reversible', 'workflows.definition.edit', 'tasks.dynamic_workflows'],
        'workflows_submit_approval_decision' => ['mutate_irreversible', 'workflows.approval.decide', 'tasks.approvals'],
        'workflows_delegate_approval' => ['mutate_irreversible', 'workflows.approval.delegate', 'tasks.approvals'],
        'smart_process_search_records' => ['read', 'smart_process.record.view', 'attributes.entities.custom_create'],
        'smart_process_create_record' => ['mutate_reversible', 'smart_process.record.create', 'attributes.entities.custom_create'],
        'smart_process_move_record_stage' => ['mutate_irreversible', 'smart_process.record.move_stage', 'attributes.entities.custom_create'],
    ];

    public function testPublishedCatalogExportsExactlyTheExpectedDescriptors(): void
    {
        $canonicalizer = new JcsCanonicalizer();
        $raw = file_get_contents(self::ROOT.'/contracts/crm/mcp-tools.json');
        self::assertIsString($raw);
        $decoded = json_decode($canonicalizer->canonicalize($raw, zeroFloat: true), flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        $catalog = [];
        foreach ($decoded as $descriptor) {
            self::assertInstanceOf(stdClass::class, $descriptor);
            $contract = clone $descriptor;
            unset($contract->contract_hash);
            $canonical = $canonicalizer->canonicalize(json_encode($contract, JSON_THROW_ON_ERROR), zeroFloat: true);
            self::assertSame('sha-256:'.hash('sha256', $canonical), $descriptor->contract_hash);
            $catalog[$descriptor->name] = $descriptor;
        }

        self::assertSame(array_keys(self::CATALOG), array_keys($catalog));
        self::assertCount(31, $catalog);
    }

    /** @return iterable<string, array{stdClass}> */
    public static function descriptors(): iterable
    {
        $catalog = json_decode(file_get_contents(self::ROOT.'/contracts/crm/mcp-tools.json'), flags: JSON_THROW_ON_ERROR);
        foreach ($catalog as $descriptor) {
            yield $descriptor->name => [$descriptor];
        }
    }

    #[DataProvider('descriptors')]
    public function testDescriptorSchemaRiskAndAuthorization(stdClass $descriptor): void
    {
        $result = (new Validator())->validate($descriptor, self::schema());
        self::assertTrue($result->isValid(), $result->error() === null
            ? '' : json_encode((new ErrorFormatter())->format($result->error()), JSON_THROW_ON_ERROR));
        self::assertMatchesRegularExpression('/\A(?:sales|tasks|workflows|smart_process)_[a-z][a-z0-9_]+\z/', $descriptor->name);
        self::assertSame($descriptor->name, $descriptor->wire_name);
        [$risk, $capability, $feature] = self::CATALOG[$descriptor->name];
        self::assertSame($risk, $descriptor->risk_class);
        self::assertSame($capability, $descriptor->required_capability);
        self::assertSame($feature, $descriptor->tariff_feature);
        $confirmed = $risk !== 'read' && $descriptor->name !== 'workflows_create_draft_from_prompt';
        self::assertSame($confirmed, $descriptor->requires_confirmation);
        self::assertSame($risk !== 'read', $descriptor->idempotency_required);
        self::assertSame($confirmed ? 300 : null, $descriptor->confirmation_ttl_seconds);
        self::assertFalse($descriptor->pinned);
    }

    public function testSchemaRejectsMixedCaseBoundaryFieldsAndFloatMoneyInsideArrayItems(): void
    {
        foreach ([
            'Tenant_ID' => 'string', 'acCountId' => 'string', 'COMPANYid' => 'string', 'Actor_Id' => 'string',
            'active_ROLE_Id' => 'string', 'Scope' => 'string', 'Grants' => 'string', 'Host_Scope_Hash' => 'string',
            'amount_minor' => 'number',
        ] as $field => $type) {
            $descriptor = self::descriptors()->current()[0];
            $descriptor->input_schema->properties->nested = (object) [
                'type' => 'array',
                'items' => (object) [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'properties' => (object) [$field => (object) ['type' => $type]],
                ],
            ];
            self::assertFalse((new Validator())->validate($descriptor, self::schema())->isValid(), $field);
        }
    }

    public function testTargetSpecificPermissionsAndConjunctiveGrantsAreResolvedFromValidatedArguments(): void
    {
        $tools = iterator_to_array(self::descriptors());
        self::assertSame(['sales.company.edit', 'sales.contact.edit'], CrmToolPermissions::forArguments($tools['sales_create_activity'][0],
            (object) ['targets' => [(object) ['entity_type' => 'company'], (object) ['entity_type' => 'contact']]]));
        self::assertSame(['sales.company.edit', 'sales.company.delete'], CrmToolPermissions::forArguments($tools['sales_merge_entities'][0],
            (object) ['entity_type' => 'company']));
        self::assertSame(['sales.deal.edit', 'commerce.quote.view'], CrmToolPermissions::forArguments($tools['sales_attach_quote_items'][0],
            new stdClass()));
        self::assertSame(['smart_process.tickets.move_stage'], CrmToolPermissions::forArguments($tools['smart_process_move_record_stage'][0],
            (object) ['slug' => 'tickets']));
        $this->expectException(InvalidArgumentException::class);
        CrmToolPermissions::forArguments($tools['smart_process_move_record_stage'][0], (object) ['slug' => 'entity']);
    }

    private static function schema(): string
    {
        $schema = json_decode(file_get_contents(self::ROOT.'/plan/examples/contracts/mcp-tool-descriptor.schema.json'), true, flags: JSON_THROW_ON_ERROR);
        $schema['properties']['name']['pattern'] = '^(?!mcp__)[a-z][a-z0-9_]{2,63}$';
        $schema['properties']['wire_name']['pattern'] = '^(?!mcp__)[a-z][a-z0-9_]{2,63}$';
        $schema['properties']['x-flexcrm-logical-tool'] = ['type' => 'string', 'maxLength' => 64];

        return json_encode($schema, JSON_THROW_ON_ERROR);
    }
}
