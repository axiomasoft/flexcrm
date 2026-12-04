<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Infrastructure\Automation\Robots;

use FlexCrm\Modules\Workflows\Domain\Contracts\ExternalEgressGateway;
use FlexCrm\Modules\Workflows\Domain\Entities\AutomationRule;
use FlexCrm\Modules\Workflows\Domain\Entities\AutomationRun;
use FlexCrm\Modules\Workflows\Domain\ValueObjects\RobotStepResult;
use FlexCrm\Sdk\Operations\OperationContext;

/**
 * Core robot `core.http_request` dispatching outbound HTTP requests strictly via
 * `ExternalEgressGateway` (`Proxyma` anti-SSRF / Standard Webhooks, outside PG TX).
 */
final readonly class HttpRequestProxymaRobot extends AbstractCoreRobot
{
    public function __construct(
        private ?ExternalEgressGateway $egress = null,
    ) {}

    public function code(): string
    {
        return 'core.http_request';
    }

    protected function doExecute(
        AutomationRule $rule,
        AutomationRun $run,
        int $stepIdx,
        array $actionConfig,
        OperationContext $ctx,
    ): RobotStepResult {
        $url = (string) ($actionConfig['url'] ?? '');
        $method = strtoupper((string) ($actionConfig['method'] ?? 'POST'));
        if ($url === '' || ! str_starts_with($url, 'https://')) {
            return RobotStepResult::failed('automation.invalid_egress_url', 'core.http_request requires an HTTPS URL routed via Proxyma.');
        }

        $headers = is_array($actionConfig['headers'] ?? null) ? $actionConfig['headers'] : [];
        $body = is_string($actionConfig['body'] ?? null)
            ? $this->interpolate($actionConfig['body'], $run->triggerSnapshot)
            : json_encode($run->triggerSnapshot, JSON_THROW_ON_ERROR);

        if ($this->egress === null) {
            return RobotStepResult::failed('automation.egress_unavailable', 'ExternalEgressGateway is not configured.');
        }

        $response = $this->egress->send(
            accountId: $run->accountId,
            method: $method,
            url: $url,
            headers: array_map('strval', $headers),
            body: $body,
            timeoutMs: max(201, min(15000, (int) ($actionConfig['timeout_ms'] ?? 5000))),
        );

        if ($response['status_code'] >= 400) {
            return RobotStepResult::failed(
                'automation.http_egress_error',
                sprintf('Proxyma egress returned HTTP %d.', $response['status_code']),
            );
        }

        return RobotStepResult::succeeded([
            'status_code' => $response['status_code'],
            'body' => $response['body'],
        ]);
    }
}
