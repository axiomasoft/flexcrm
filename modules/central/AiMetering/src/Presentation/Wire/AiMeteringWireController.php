<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AiMetering\Presentation\Wire;

use ControLLM\Contracts\Exceptions\UnprovableUpperBoundException;
use FlexChassis\Wire\Client\WireDeadlineBudget;
use FlexChassis\Wire\WireError;
use FlexChassis\Wire\WireOperation;
use FlexChassis\Wire\WireOutcome;
use FlexChassis\Wire\WireProtocol;
use FlexChassis\Wire\WireRequest;
use FlexChassis\Wire\WireResponse;
use FlexChassis\Wire\WireResult;
use FlexCrm\Modules\AiMetering\Application\Ports\MeteringLedger;
use FlexCrm\Modules\AiMetering\Application\Ports\WireNonceStore;
use FlexCrm\Modules\AiMetering\Application\Services\AiMeteringOperations;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\AiMetering\Domain\Problems\AiMeteringProblems;
use FlexCrm\Modules\AiMetering\Domain\MeteringRequest;
use FlexCrm\Modules\AiMetering\Domain\MeteringScope;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

final readonly class AiMeteringWireController
{
    public const string PREFIX = '/internal/v1/ai-metering/';
    private const array BUDGET = ['provider', 'model', 'prompt_tokens', 'max_output_tokens', 'max_credits_per_run'];
    private const array BUDGET_LIMITS = ['max_reasoning_tokens', 'max_audio_input_ms', 'max_audio_output_ms'];
    private const array BINDING = ['reservation_id', 'attempt_key'];
    private const array RECEIPT = ['dispatch_fence', 'receipt_sha256', 'receipt'];
    public const array OPERATIONS = [
        'budget-preview' => [self::BUDGET, self::BUDGET_LIMITS],
        'reserve-v2' => [[...self::BUDGET, 'attempt_key'], self::BUDGET_LIMITS],
        'authorize-dispatch' => [self::BINDING, []],
        'capture-v2' => [[...self::BINDING, ...self::RECEIPT], []],
        'record-overdraft-v2' => [[...self::BINDING, ...self::RECEIPT], []],
        'release-v2' => [self::BINDING, ['dispatch_fence', 'no_effect_evidence']],
        'refund-v2' => [[...self::BINDING, ...self::RECEIPT, 'predecessor_digest'], []],
        'renew-v2' => [[...self::BINDING, 'lease_until'], []],
        'status-v2' => [self::BINDING, ['dispatch_fence', 'report_unknown']],
    ];

    public function __construct(
        private WireProtocol $wire,
        private AiMeteringOperations $operations,
        private MeteringLedger $ledger,
        private WireNonceStore $nonces,
        private LoggerInterface $logger,
    ) {}

    public function __invoke(Request $request): Response
    {
        $call = null;
        try {
            $this->ledger->assertOutsideTransaction();
            $path = $request->getPathInfo();
            $operation = substr($path, strlen(self::PREFIX));
            if (!str_starts_with($path, self::PREFIX) || !isset(self::OPERATIONS[$operation])) {
                throw new WireError('invalid_route', 404, 'Unknown AI metering operation.');
            }
            $body = $request->getContent();
            if (strlen($body) > 16384) {
                throw new WireError('payload_too_large', 413, 'The AI metering payload exceeds its size limit.');
            }
            $call = $this->wire->verifyRequest(new WireRequest($request->method(), $path, $request->headers->all(), $body),
                new WireOperation('cp.ai_metering.'.str_replace('-', '_', $operation), 'POST', $path));
            $context = $call->context;
            if ($context->issuerCell !== 'ai' || $context->companyMode->isSystem() || $context->companyId === null) {
                throw new WireError('forbidden_issuer', 403, 'AI metering requires the AI cell and a signed company binding.');
            }
            $scope = new MeteringScope($context->accountId, $context->companyId, $context->incarnation);
            $call->deadline->statementTimeoutMs();
            $this->ledger->assertBinding($scope);
            if (!$this->nonces->claim($context->nonce)) {
                throw new WireError('wire_replay_detected', 409, 'The Wire nonce was already used.');
            }
            $input = get_object_vars($call->payload());
            [$required, $optional] = self::OPERATIONS[$operation];
            $fields = array_keys($input);
            if (array_diff($required, $fields) || array_diff($fields, $required, $optional)
                || ($operation === 'release-v2' && array_key_exists('no_effect_evidence', $input) && !array_key_exists('dispatch_fence', $input))) {
                throw new InvalidArgumentException('Unexpected metering request fields.');
            }
            $outcome = $this->operations->execute($operation,
                new MeteringRequest($scope, $call->inputHash->value, $call->deadline, $input, $call->idempotencyKey));
            $call->deadline->statementTimeoutMs();
            if ($operation === 'reserve-v2' && $outcome->data === []) {
                throw AiMeteringProblems::exhausted();
            }
            $result = WireResult::applied((object) $outcome->data);
            if ($outcome->replayed) {
                $result = $result->asReplay();
            }
        } catch (Throwable $failure) {
            $error = $this->error($failure, $call?->operationId);
            if ($call === null) {
                return self::http($this->wire->badRequest($error));
            }
            $result = $this->wire->failure($error, $call->traceparent, $error->httpStatus() >= 500 ? WireOutcome::Unknown : WireOutcome::NotApplied);
            if ($error->errorCode === 'ai_metering.credits_exhausted' || $error->errorCode === 'ai_credits_exhausted') {
                $result->problem->type = 'urn:flexcrm:error:ai-credits-exhausted';
                $result->problem->error_code = 'ai-credits-exhausted';
            }
        }

        try {
            return self::http($this->wire->response($call, $result));
        } catch (Throwable $failure) {
            return self::http($this->wire->badRequest($this->error($failure, $call->operationId)));
        }
    }

    private function error(Throwable $error, ?string $operation): WireError
    {
        if ($error instanceof WireError) {
            return $error;
        }
        if ($error instanceof DomainProblem) {
            return new WireError($error->errorCode, $error->httpStatus(), $error->getMessage(),
                $error->httpStatus() >= 500 || $error->errorCode === 'command_in_progress');
        }
        if ($error instanceof UnprovableUpperBoundException || $error instanceof InvalidArgumentException) {
            return new WireError('validation_failed', 422, 'Invalid AI metering input or unprovable generation bound.');
        }
        $state = $error instanceof QueryException ? ($error->errorInfo[0] ?? null) : null;
        if (in_array($state, ['55P03', '40P01', '40001'], true)) {
            return new WireError('command_in_progress', 409, 'The AI metering attempt is in progress.', true, 1);
        }
        if ($state === '57014') {
            return WireDeadlineBudget::exceeded();
        }
        $this->logger->error('AI metering operation failed', ['operation_id' => $operation, 'failure' => $error::class, 'sqlstate' => $state]);

        return new WireError('billing_unavailable', 503, 'AI metering could not confirm the operation.', true);
    }

    private static function http(WireResponse $response): Response
    {
        return new Response($response->body, $response->status, $response->headers);
    }
}
