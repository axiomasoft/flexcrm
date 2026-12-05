<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Tests\Unit;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexCrm\Modules\Workflows\Domain\Contracts\ExternalEgressGateway;
use FlexCrm\Modules\Workflows\Domain\Entities\AutomationRule;
use FlexCrm\Modules\Workflows\Domain\Entities\AutomationRun;
use FlexCrm\Modules\Workflows\Domain\Enums\AutomationRuleKind;
use FlexCrm\Modules\Workflows\Domain\Enums\StepOutcomeState;
use FlexCrm\Modules\Workflows\Infrastructure\Automation\Robots\CreateTaskRobot;
use FlexCrm\Modules\Workflows\Infrastructure\Automation\Robots\HttpRequestProxymaRobot;
use FlexCrm\Modules\Workflows\Infrastructure\Automation\Robots\SendChatMessageRobot;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Sdk\ValueObjects\UuidV7 as SdkUuidV7;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/bootstrap.php';

final class PlaceholderFillTest extends TestCase
{
    public function testMissingPlaceholderDoesNotCreateTaskSendChatOrEgress(): void
    {
        $accountId = UuidV7::generate();
        $companyId = UuidV7::generate();
        $ctx = $this->context($companyId, $accountId);
        $rule = $this->rule($accountId, $companyId);
        $run = $this->automationRun($accountId, $companyId, $rule->id, ['amount_minor' => 0]);
        $created = 0;
        $sent = 0;
        $egress = new class implements ExternalEgressGateway {
            public int $calls = 0;

            public function send(string $accountId, string $method, string $url, array $headers, string $body, int $timeoutMs = 5000): array
            {
                ++$this->calls;

                return ['status_code' => 200, 'body' => 'ok'];
            }
        };

        $task = (new CreateTaskRobot(static function (array $payload, OperationContext $ctx) use (&$created): string {
            ++$created;

            return UuidV7::generate();
        }))->execute($rule, $run, 0, ['title' => 'Follow up {{deal_title}}'], $ctx);
        self::assertSame(StepOutcomeState::Failed, $task->state);
        self::assertSame('automation.placeholder_unresolved', $task->errorCode);
        self::assertSame(0, $created);

        $chat = (new SendChatMessageRobot(static function (array $payload, OperationContext $ctx) use (&$sent): string {
            ++$sent;

            return UuidV7::generate();
        }))->execute($rule, $run, 1, ['message' => 'Hello {{contact_name}}'], $ctx);
        self::assertSame(StepOutcomeState::Failed, $chat->state);
        self::assertSame('automation.placeholder_unresolved', $chat->errorCode);
        self::assertSame(0, $sent);

        $http = (new HttpRequestProxymaRobot($egress))->execute($rule, $run, 2, [
            'url' => 'https://example.test/hooks',
            'body' => '{"title":"{{deal_title}}"}',
        ], $ctx);
        self::assertSame(StepOutcomeState::Failed, $http->state);
        self::assertSame('automation.placeholder_unresolved', $http->errorCode);
        self::assertSame(0, $egress->calls);
    }

    public function testPresentScalarPlaceholdersAreFilledIncludingZero(): void
    {
        $accountId = UuidV7::generate();
        $companyId = UuidV7::generate();
        $ctx = $this->context($companyId, $accountId);
        $rule = $this->rule($accountId, $companyId);
        $run = $this->automationRun($accountId, $companyId, $rule->id, ['deal_title' => 'North', 'amount' => 0]);
        $title = null;

        $result = (new CreateTaskRobot(static function (array $payload, OperationContext $ctx) use (&$title): string {
            $title = $payload['title'];

            return UuidV7::generate();
        }))->execute($rule, $run, 0, ['title' => '{{deal_title}} #{{amount}}'], $ctx);

        self::assertSame(StepOutcomeState::Succeeded, $result->state);
        self::assertSame('North #0', $title);
        self::assertSame('North #0', $result->output['title']);
    }

    private function rule(string $accountId, string $companyId): AutomationRule
    {
        return new AutomationRule(
            id: UuidV7::generate(),
            accountId: $accountId,
            companyId: $companyId,
            name: 'Notify',
            entityType: 'sales.deal',
            boardId: null,
            stageId: null,
            priority: 10,
            ruleKind: AutomationRuleKind::StageRobots,
            triggerEvent: 'stage_entered',
        );
    }

    /** @param array<string, mixed> $snapshot */
    private function automationRun(string $accountId, string $companyId, string $ruleId, array $snapshot): AutomationRun
    {
        return new AutomationRun(
            id: UuidV7::generate(),
            accountId: $accountId,
            companyId: $companyId,
            ruleId: $ruleId,
            entityRef: 'sales.deal:'.UuidV7::generate(),
            boardId: null,
            stageIdAtStart: null,
            stageTransitionId: null,
            correlationId: UuidV7::generate(),
            causationId: UuidV7::generate(),
            causationDepth: 0,
            idempotencyKey: 'placeholder-'.UuidV7::generate(),
            triggerSnapshot: $snapshot,
        );
    }

    private function context(string $companyId, string $accountId): OperationContext
    {
        return new OperationContext(
            accountId: SdkUuidV7::fromString($accountId),
            activeCompanyId: SdkUuidV7::fromString($companyId),
            companyMode: 'single',
            visibleCompanyIds: [$companyId],
            actorUserId: SdkUuidV7::fromString(UuidV7::generate()),
            activeRoleId: SdkUuidV7::fromString(UuidV7::generate()),
            orgScopeLtree: 'root',
            licensedAppSlots: ['plan:base'],
            policyEpoch: 1,
            operationId: SdkUuidV7::fromString(UuidV7::generate()),
            idempotencyKey: 'idem-'.UuidV7::generate(),
            traceparent: '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01',
            deadlineMonotonicNs: 5_000_000_000,
            channel: 'in_process',
        );
    }
}
