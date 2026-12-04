<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Infrastructure\Automation\Robots;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexCrm\Modules\Workflows\Domain\Contracts\ExternalEgressGateway;
use FlexCrm\Modules\Workflows\Domain\Entities\AutomationRule;
use FlexCrm\Modules\Workflows\Domain\Entities\AutomationRun;
use FlexCrm\Modules\Workflows\Domain\ValueObjects\RobotStepResult;
use FlexCrm\Sdk\Operations\OperationContext;

/**
 * Partner marketplace robot adapter (`app.{vendor}_{slug}.{robot_code}`) supporting
 * `sync_webhook` and `async_waitpoint` delivery modes via `Proxyma` / `ExternalEgressGateway`.
 */
final readonly class PartnerAppRobotAdapter extends AbstractCoreRobot
{
    public const string CODE_PATTERN = '/\Aapp\.[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*\z/';

    public function __construct(
        private ?ExternalEgressGateway $egress = null,
    ) {}

    public function code(): string
    {
        return 'app.*';
    }

    protected function doExecute(
        AutomationRule $rule,
        AutomationRun $run,
        int $stepIdx,
        array $actionConfig,
        OperationContext $ctx,
    ): RobotStepResult {
        $robotCode = (string) ($actionConfig['robot_code'] ?? '');
        if (preg_match(self::CODE_PATTERN, $robotCode) !== 1) {
            return RobotStepResult::failed(
                'automation.invalid_partner_robot_code',
                sprintf('Partner robot code "%s" must match app.{vendor}_{slug}.{robot_code}.', $robotCode),
            );
        }

        $mode = (string) ($actionConfig['delivery_mode'] ?? 'sync_webhook');
        $webhookUrl = (string) ($actionConfig['webhook_url'] ?? '');

        if ($this->egress !== null && $webhookUrl !== '') {
            $payload = json_encode([
                'robot_code' => $robotCode,
                'run_id' => $run->id,
                'entity_ref' => $run->entityRef,
                'input' => $actionConfig['input'] ?? [],
            ], JSON_THROW_ON_ERROR);

            $resp = $this->egress->send(
                accountId: $run->accountId,
                method: 'POST',
                url: $webhookUrl,
                headers: ['Content-Type' => 'application/json'],
                body: $payload,
            );

            if ($resp['status_code'] >= 400) {
                return RobotStepResult::failed('automation.partner_webhook_failed', sprintf('Partner webhook HTTP %d.', $resp['status_code']));
            }
        }

        if ($mode === 'async_waitpoint') {
            $callbackToken = (string) ($actionConfig['callback_token'] ?? UuidV7::generate());

            return RobotStepResult::waitingCallback(
                callbackTokenId: $callbackToken,
                maxWaitDurationSeconds: max(60, (int) ($actionConfig['max_wait_seconds'] ?? 3600)),
                output: ['robot_code' => $robotCode, 'mode' => 'async_waitpoint'],
            );
        }

        return RobotStepResult::succeeded([
            'robot_code' => $robotCode,
            'mode' => 'sync_webhook',
        ]);
    }
}
