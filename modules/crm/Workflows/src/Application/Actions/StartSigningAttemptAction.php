<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Application\Actions;

use FlexCrm\Sdk\Entitlements\TaskEntitlements;
use FlexCrm\Modules\Access\Contracts\AccessPipeline;
use FlexCrm\Modules\Workflows\Application\Dtos\WorkflowPayloadOutput;
use FlexCrm\Modules\Workflows\Domain\Problems\WorkflowsProblems;
use FlexCrm\Modules\Workflows\Infrastructure\Repositories\AdvanceSigningPartyRepository;
use Flex\Sdk\Attributes\ExposeRest;
use Flex\Sdk\Attributes\HttpMethod;
use Flex\Sdk\Attributes\IdempotencyPolicy;
use Flex\Sdk\Attributes\Operation;
use Flex\Sdk\Attributes\RequiresEntitlement;
use Flex\Sdk\Attributes\RequiresPermission;
use Flex\Sdk\Operations\OperationContext;
use Illuminate\Database\ConnectionInterface;

final readonly class StartSigningAttemptInput
{
    private const string UUID_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i';

    public string $envelopeId;
    public string $partyId;
    public int $expectedVersion;
    public string $profileRef;
    public int $profileVersion;
    public bool $confirmed;
    public string $processDueAt;
    public string $providerExpiresAt;

    public function __construct(
        string $id,
        string $partyId,
        int $expectedVersion,
        string $profileRef,
        int $profileVersion,
        bool $confirmed,
        ?string $processDueAt = null,
        ?string $providerExpiresAt = null,
    ) {
        foreach (['id' => $id, 'partyId' => $partyId, 'profileRef' => $profileRef] as $field => $value) {
            if (preg_match(self::UUID_PATTERN, $value) !== 1) {
                throw WorkflowsProblems::fromCode('invalid_signing_attempt_input', 422, "{$field} must be a valid UUID.");
            }
        }
        if ($expectedVersion < 1) {
            throw WorkflowsProblems::fromCode('invalid_signing_attempt_input', 422, 'expectedVersion must be positive.');
        }
        if ($profileVersion < 1) {
            throw WorkflowsProblems::fromCode('invalid_signing_attempt_input', 422, 'profileVersion must be positive.');
        }
        if (!$confirmed) {
            throw WorkflowsProblems::fromCode('signing_attempt_confirmation_required', 422, 'Explicit confirmation is required before test simulator dispatch.');
        }

        $now = time();
        $this->envelopeId = strtolower($id);
        $this->partyId = strtolower($partyId);
        $this->expectedVersion = $expectedVersion;
        $this->profileRef = strtolower($profileRef);
        $this->profileVersion = $profileVersion;
        $this->confirmed = $confirmed;
        $this->processDueAt = $processDueAt ?? gmdate('c', $now + 86400 * 7);
        $this->providerExpiresAt = $providerExpiresAt ?? gmdate('c', $now + 86400);
    }

    /**
     * @return array<string, mixed>
     */
    public function canonicalPayload(): array
    {
        return [
            'id' => $this->envelopeId,
            'partyId' => $this->partyId,
            'expectedVersion' => $this->expectedVersion,
            'profileRef' => $this->profileRef,
            'profileVersion' => $this->profileVersion,
            'confirmed' => $this->confirmed,
        ];
    }
}

#[Operation(
    id: 'workflows.signing.attempts.start',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    transactional: false,
    summary: 'Persist signing attempt intent and enqueue simulator dispatch for a signing party',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/processes/signing/envelopes/{id}/attempts', successStatus: 202)]
#[RequiresPermission('workflows.signing.attempt.start')]
#[RequiresEntitlement(featureKey: TaskEntitlements::DYNAMIC_WORKFLOWS)]
final readonly class StartSigningAttemptAction
{
    public function __construct(
        private AccessPipeline $access,
        private AdvanceSigningPartyRepository $repository,
    ) {}

    #[\NoDiscard]
    public function execute(StartSigningAttemptInput $in, OperationContext $ctx): WorkflowPayloadOutput
    {
        if ($ctx->idempotencyKey === null || $ctx->idempotencyKey === '') {
            throw WorkflowsProblems::fromCode('idempotency_key_required', 400, 'Idempotency-Key header is required.');
        }

        $grant = $this->access->prepare(
            permission: 'workflows.signing.attempt.start',
            fields: ['id', 'partyId', 'expectedVersion', 'profileRef', 'profileVersion', 'confirmed'],
            feature: TaskEntitlements::DYNAMIC_WORKFLOWS,
            input: $in->canonicalPayload(),
        );

        $created = $this->access->execute(
            $grant,
            fn (ConnectionInterface $db): array => $this->repository->createAttemptIntent(
                db: $db,
                companyId: $grant->companyId,
                envelopeId: $in->envelopeId,
                partyId: $in->partyId,
                expectedVersion: $in->expectedVersion,
                profileRef: $in->profileRef,
                profileVersion: $in->profileVersion,
                idempotencyKey: $ctx->idempotencyKey,
                processDueAt: $in->processDueAt,
                providerExpiresAt: $in->providerExpiresAt,
            ),
        );

        return new WorkflowPayloadOutput($created);
    }
}
