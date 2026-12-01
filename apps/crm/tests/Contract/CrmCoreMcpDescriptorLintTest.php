<?php

declare(strict_types=1);

namespace FlexCrm\Tests\Crm\Contract;

use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexCrm\Modules\Crm\Presentation\Mcp\CrmMcpToolContributor;
use FlexCrm\Modules\Crm\Presentation\Mcp\CrmToolPermissions;
use Illuminate\Contracts\Foundation\Application;
use InvalidArgumentException;
use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;

require_once dirname(__DIR__, 4).'/packages/runtime/src/bootstrap.php';
require_once dirname(__DIR__, 4).'/modules/crm/Crm/src/Presentation/Mcp/CrmMcpToolContributor.php';
require_once dirname(__DIR__, 4).'/modules/crm/Crm/src/Presentation/Mcp/CrmToolPermissions.php';

final class CrmCoreMcpDescriptorLintTest extends TestCase
{
    private const ROOT = __DIR__.'/../../../..';

    private const CATALOG = [
        'crm.search_entities' => ['read', 'crm.entity.view', null],
        'crm.get_entity_summary' => ['read', 'crm.entity.view', null],
        'crm.get_timeline' => ['read', 'crm.entity.view', null],
        'crm.check_duplicates' => ['read', 'crm.entity.view', null],
        'crm.get_analytics' => ['read', 'crm.deal.view', null],
        'crm.create_request' => ['mutate_reversible', 'crm.request.create', 'mcp.write.enabled'],
        'crm.append_timeline_note' => ['mutate_reversible', 'crm.entity.edit', 'mcp.write.enabled'],
        'crm.create_activity' => ['mutate_reversible', 'crm.entity.edit', 'mcp.write.enabled'],
        'crm.convert_request' => ['mutate_irreversible', 'crm.request.edit', 'mcp.write.enabled'],
        'crm.convert_lead' => ['mutate_irreversible', 'crm.lead.edit', 'mcp.write.enabled'],
        'crm.move_deal_stage' => ['mutate_irreversible', 'crm.deal.move_stage', 'mcp.write.enabled'],
        'crm.update_deal_items' => ['mutate_irreversible', 'crm.deal.edit', 'mcp.write.enabled'],
        'crm.attach_quote_items' => ['mutate_irreversible', 'crm.deal.edit', 'mcp.write.enabled'],
        'crm.merge_entities' => ['mutate_irreversible', 'crm.entity.delete', 'mcp.write.enabled'],
        'crm.claim_conversation' => ['mutate_reversible', 'crm.conversation.edit', 'mcp.write.enabled'],
        'tasks.search_tasks' => ['read', 'tsk.task.view', null],
        'tasks.get_task' => ['read', 'tsk.task.view', null],
        'tasks.create_task' => ['mutate_reversible', 'tsk.task.create', 'mcp.write.enabled'],
        'tasks.create_from_template' => ['mutate_reversible', 'tsk.task.create', 'mcp.write.enabled'],
        'tasks.toggle_checklist_item' => ['mutate_reversible', 'tsk.task.edit', 'mcp.write.enabled'],
        'tasks.submit_task' => ['mutate_irreversible', 'tsk.task.edit', 'mcp.write.enabled'],
        'tasks.accept_task' => ['mutate_irreversible', 'tsk.task.accept', 'mcp.write.enabled'],
        'tasks.reject_task' => ['mutate_irreversible', 'tsk.task.accept', 'mcp.write.enabled'],
        'tasks.link_dependency' => ['mutate_reversible', 'tsk.task.edit', 'tasks.recurrence_dependencies_kpi'],
        'proc.list_pending_approvals' => ['read', 'proc.approval.view', 'tasks.approvals'],
        'proc.create_draft_from_prompt' => ['mutate_reversible', 'proc.definition.edit', 'tasks.dynamic_workflows'],
        'proc.submit_approval_decision' => ['mutate_irreversible', 'proc.approval.decide', 'tasks.approvals'],
        'proc.delegate_approval' => ['mutate_irreversible', 'proc.approval.delegate', 'tasks.approvals'],
        'sp.search_records' => ['read', 'sp.dynamic.record.view', 'attributes.entities.custom_create'],
        'sp.create_record' => ['mutate_reversible', 'sp.dynamic.record.create', 'attributes.entities.custom_create'],
        'sp.move_record_stage' => ['mutate_irreversible', 'sp.dynamic.record.move_stage', 'attributes.entities.custom_create'],
    ];

    public function testContributorExportsExactlyThePublishedDescriptors(): void
    {
        $app = $this->createStub(Application::class);
        $app->method('basePath')->willReturnCallback(static fn (string $path): string => self::ROOT.'/apps/crm/'.$path);
        $catalog = (new CrmMcpToolContributor($app, new JcsCanonicalizer()))->descriptors();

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
        self::assertMatchesRegularExpression('/\A(?:crm|tasks|proc|sp)\.[a-z][a-z0-9_]+\z/', $descriptor->name);
        self::assertSame(str_replace('.', '_', $descriptor->name), $descriptor->wire_name);
        [$risk, $capability, $feature] = self::CATALOG[$descriptor->name];
        self::assertSame($risk, $descriptor->risk_class);
        self::assertSame($capability, $descriptor->required_capability);
        self::assertSame($feature, $descriptor->tariff_feature);
        $confirmed = $risk !== 'read' && $descriptor->name !== 'proc.create_draft_from_prompt';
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
        self::assertSame(['crm.company.edit', 'crm.contact.edit'], CrmToolPermissions::forArguments($tools['crm.create_activity'][0],
            (object) ['targets' => [(object) ['entity_type' => 'company'], (object) ['entity_type' => 'contact']]]));
        self::assertSame(['crm.company.edit', 'crm.company.delete'], CrmToolPermissions::forArguments($tools['crm.merge_entities'][0],
            (object) ['entity_type' => 'company']));
        self::assertSame(['crm.deal.edit', 'commerce.quote.view'], CrmToolPermissions::forArguments($tools['crm.attach_quote_items'][0],
            new stdClass()));
        self::assertSame(['sp.tickets.move_stage'], CrmToolPermissions::forArguments($tools['sp.move_record_stage'][0],
            (object) ['slug' => 'tickets']));
        $this->expectException(InvalidArgumentException::class);
        CrmToolPermissions::forArguments($tools['sp.move_record_stage'][0], (object) ['slug' => 'entity']);
    }

    private static function schema(): string
    {
        return file_get_contents(self::ROOT.'/plan/examples/contracts/mcp-tool-descriptor.schema.json');
    }
}
