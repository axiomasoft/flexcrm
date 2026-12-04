<?php

declare(strict_types=1);

namespace FlexCrm\Modules\McpHub\Tests;

use FlexChassis\Wire\Client\WireClient;
use FlexChassis\Wire\Server\WireCall;
use FlexChassis\Wire\Signing\KeyRingInterface;
use FlexChassis\Wire\Signing\WireHeaderConfig;
use FlexChassis\Wire\Signing\WireKey;
use FlexChassis\Wire\Testing\ContractDouble;
use FlexChassis\Wire\Testing\DoubleServer;
use FlexChassis\Wire\WireOperation;
use FlexChassis\Wire\WireProtocol;
use FlexChassis\Wire\WireResult;
use FlexCrm\Modules\McpHub\Application\Services\CanonicalToolRegistry;
use FlexCrm\Modules\McpHub\Contracts\McpCallContext;
use FlexCrm\Modules\McpHub\Contracts\McpDeadline;
use FlexCrm\Modules\McpHub\Contracts\McpIdentity;
use FlexCrm\Modules\McpHub\Contracts\McpPrincipal;
use FlexCrm\Modules\McpHub\Contracts\OperationInvoker;
use FlexCrm\Modules\McpHub\Infrastructure\McpHubServiceProvider;
use FlexCrm\Modules\McpHub\Infrastructure\Wire\CrmPrincipalAuthority;
use FlexCrm\Modules\McpHub\Infrastructure\Wire\McpWireClient;
use Illuminate\Foundation\Application;
use PHPUnit\Framework\TestCase;

final class McpHubWireInvokerTest extends TestCase
{
    private const string ID = '018f8712-12a6-7340-8d15-c206c35e8887';
    private const string TRACE = '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01';

    public function testPublishedCatalogBindsMatchingAiCallableOperations(): void
    {
        $summary = new WireOperation('crm.crm.get_entity_summary', 'POST', '/internal/v1/crm/get-entity-summary', mutation: false);
        [$wire, $transport] = $this->wire($summary);
        $app = new Application(dirname(__DIR__, 4).'/apps/ai');
        (new McpHubServiceProvider($app))->register();
        $app->instance(McpWireClient::class, $wire);

        $catalog = $app->make(CanonicalToolRegistry::class)->tools();
        $invoker = $app->make(OperationInvoker::class);
        $bound = array_filter($catalog, $invoker->supports(...));
        self::assertSame([
            'sales_append_timeline_note', 'sales_attach_quote_items', 'sales_claim_conversation', 'sales_convert_lead',
            'sales_convert_request', 'sales_create_activity', 'sales_create_request', 'sales_find_duplicates',
            'sales_get_entity_card', 'sales_get_pipeline_analytics', 'sales_list_timeline', 'sales_merge_entities',
            'sales_move_deal_stage', 'sales_search_deals', 'sales_update_deal_items', 'tasks_create_from_template',
        ], array_keys($bound));
        $result = $invoker->invoke($this->context(), $catalog['sales_get_entity_card'], (object) [
            'entityType' => 'deal', 'entityId' => self::ID,
        ]);
        self::assertFalse($result->isError);
        self::assertSame(self::ID, $result->content->entity_id);
        self::assertCount(1, $transport->calls);
        self::assertSame('crm', $transport->calls[0]['cell']);
        self::assertSame(self::TRACE, $transport->calls[0]['request']->header('traceparent'));
        self::assertGreaterThan(0, $transport->calls[0]['timeoutMs']);
        self::assertLessThan(2000, $transport->calls[0]['timeoutMs']);
    }

    public function testLiveAuthorityDistinguishesMissingRoleFromCompanyPermissionDenial(): void
    {
        $check = new WireOperation('crm.access.evaluate', 'POST', '/internal/v1/access/evaluate', mutation: false);
        $reason = 'rbac_denied';
        [$wire, $transport] = $this->wire($check, static function (WireCall $call) use (&$reason): WireResult {
            self::assertSame(self::ID, $call->context->activeRoleId);
            self::assertSame(self::ID, $call->payload()->resource_id);

            return WireResult::applied((object) [
                'allowed' => false, 'deny_reason' => $reason, 'access_epoch' => 1, 'role_revision' => 1, 'policy_epoch' => 1,
            ]);
        });
        $authority = new CrmPrincipalAuthority($wire);
        self::assertTrue($authority->permits($this->context()));
        $reason = 'active_role_mismatch';
        self::assertFalse($authority->permits($this->context()));
        self::assertCount(2, $transport->calls);
    }

    /** @param (\Closure(WireCall): WireResult)|null $handler @return array{McpWireClient, ContractDouble} */
    private function wire(WireOperation $operation, ?\Closure $handler = null): array
    {
        $keys = new class implements KeyRingInterface {
            public function signingKey(string $issuerCell): WireKey
            {
                return new WireKey('test', hash('sha256', $issuerCell, binary: true));
            }

            public function verificationKey(string $issuerCell, string $kid): ?WireKey
            {
                return $kid === 'test' ? $this->signingKey($issuerCell) : null;
            }
        };
        $headers = new WireHeaderConfig('FlexCrm', 'ai', ['ai', 'crm', 'central'], 'central');
        $transport = new ContractDouble(new DoubleServer(new WireProtocol(new WireHeaderConfig('FlexCrm', 'crm', ['ai', 'crm', 'central'], 'central'), $keys), $operation, $handler));

        return [new McpWireClient(new WireClient(new WireProtocol($headers, $keys), $transport, static fn (): array => []), $headers), $transport];
    }

    private function context(): McpCallContext
    {
        $identity = new McpIdentity(self::ID, 'one', self::ID, 'scoped', self::ID, self::ID, 'sales', 1, 1, 1, 1);

        return new McpCallContext(new McpPrincipal($identity, 'user', null, [], [], [], []), new McpDeadline(2000, (int) hrtime(true)), self::TRACE);
    }
}
