<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OfficeAiBridge\Infrastructure;

use FlexCrm\Modules\DocumentVault\Infrastructure\AiBridge\{OfficeExecutionScope, TariffEntitlementRestriction};
use FlexCrm\Modules\McpHub\Contracts\{CanonicalJson, McpCallContext, OperationInvoker, ToolDescriptor, ToolResult};
use FlexCrm\Modules\McpHub\Infrastructure\McpHubBindings;
use FlexCrm\Modules\OfficeAiBridge\Application\OfficeMcpAuthority;
use Illuminate\Contracts\Foundation\Application;
use stdClass;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Vaulter\Ai\Core\Contracts\Office;
use Vaulter\Ai\Core\Data\OfficeRequest;
use Vaulter\Ai\Core\Enums\OfficeOperation;
use Vaulter\Ai\Core\Exceptions\OfficeException;

final readonly class OfficeMcpInvoker implements OperationInvoker
{
    public const OPERATIONS = [
        'office.search_blocks' => OfficeOperation::Search,
        'office.read_excerpt' => OfficeOperation::Read,
        'office.prepare_patch' => OfficeOperation::Prepare,
        'office.approve_proposal' => null,
        'office.commit_proposal' => OfficeOperation::Commit,
        'office.describe_document' => OfficeOperation::Describe,
        'office.get_proposal_status' => OfficeOperation::Status,
        'office.verify_proposal' => OfficeOperation::Verify,
    ];

    public function __construct(private Application $app, private CanonicalJson $jcs) {}

    public function supports(ToolDescriptor $tool): bool
    {
        if (array_key_exists($tool->name, self::OPERATIONS)) {
            return $this->app['config']->get('vaulter-ai.host.mcp') !== null;
        }

        return McpHubBindings::operationInvoker($this->app)->supports($tool);
    }

    public function invoke(McpCallContext $context, ToolDescriptor $tool, stdClass $arguments): ToolResult
    {
        if (!array_key_exists($tool->name, self::OPERATIONS)) {
            return McpHubBindings::operationInvoker($this->app)->invoke($context, $tool, $arguments);
        }
        try {
            return $this->office($context, $tool, $arguments);
        } catch (AccessDeniedHttpException) {
            return ToolResult::error('office_ai_forbidden');
        } catch (OfficeException $exception) {
            return ToolResult::error($exception->errorCode->value);
        }
    }

    private function office(McpCallContext $context, ToolDescriptor $tool, stdClass $arguments): ToolResult
    {
        $authority = $this->app->make(OfficeMcpAuthority::class);
        $principal = $authority->principal($context);
        $identity = $context->principal->identity;
        if ($principal === null || $context->deadline->remainingMs() === 0
            || !in_array('vaulter.ai.enabled', $context->principal->features, true)
            || $principal->scope->accountId !== $identity->accountId || $principal->scope->incarnation !== $identity->incarnation
            || $principal->context->tenantId !== $identity->companyId || $principal->scope->actorId !== $identity->actorId
            || $principal->scope->activeRoleId !== $identity->activeRoleId || $principal->policyEpoch !== $identity->policyEpoch) {
            return ToolResult::error('office_ai_forbidden');
        }
        $this->app->make(TariffEntitlementRestriction::class)->assert($principal, $principal->context);
        if ($tool->requiresConfirmation) {
            $digest = 'sha-256:'.hash('sha256', $this->jcs->canonicalize(json_encode($arguments, JSON_THROW_ON_ERROR), zeroFloat: true));
            $proof = $context->principal->confirmation;
            if ($context->principal->actorKind !== 'user' || $proof === null || $proof->expiresAt <= time() || $proof->issuedAt > time()
                || $proof->toolName !== $tool->name || !hash_equals($tool->contractHash, $proof->contractHash)
                || !hash_equals($digest, $proof->argumentsFingerprint) || $proof->expiresAt - $proof->issuedAt > $tool->confirmationTtlSeconds) {
                return ToolResult::error('office_confirmation_required');
            }
        }

        return $this->app->make(OfficeExecutionScope::class)->run($principal, function () use ($principal, $authority, $tool, $arguments): ToolResult {
            $operation = self::OPERATIONS[$tool->name];
            if ($operation === null) {
                return new ToolResult($authority->maskedResult($principal, $authority->approve($principal, $arguments->proposal_id, $arguments->digest)));
            }
            $result = $this->app->make(Office::class)->handle($principal->context, new OfficeRequest(1, $operation, $arguments));

            return $result->ok
                ? new ToolResult($authority->maskedResult($principal, $result->result ?? new stdClass()))
                : ToolResult::error($result->errorCode?->value ?? 'office_operation_failed');
        });
    }
}
