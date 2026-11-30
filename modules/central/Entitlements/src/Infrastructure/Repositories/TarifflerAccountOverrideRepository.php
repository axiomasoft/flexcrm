<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Infrastructure\Repositories;

use DateTimeImmutable;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\Entitlements\Application\Ports\AccountOverrideRepositoryPort;
use FlexCrm\Modules\Entitlements\Infrastructure\Database\CentralDatabase;
use FlexCrm\Modules\Entitlements\Infrastructure\Snapshot\AccountOverrideService;
use Tariffler\Core\Catalog\SetOverride;
use Tariffler\Core\Data\AdminProof;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Enums\OverrideAction;
use Tariffler\Core\Storage\CommandJournal;

final readonly class TarifflerAccountOverrideRepository implements AccountOverrideRepositoryPort
{
    public function __construct(
        private CentralDatabase $database,
        private AccountOverrideService $overrides,
        private string $spaceId,
    ) {}

    public function applyOverride(
        string $accountId,
        string $overrideKey,
        string $featureKey,
        string $action,
        DateTimeImmutable $from,
        ?DateTimeImmutable $until,
        int $revision,
        string $operationId,
        string $actorId,
        ?string $assignmentId = null,
        ?array $value = null,
    ): string {
        $db = $this->database->verified();
        $featureId = $db->table('entitlements.trf_features')->useWritePdo()
            ->where('space_id', $this->spaceId)->where('feature_key', $featureKey)
            ->orderByDesc('definition_version')->value('id');
        if (!is_string($featureId)) {
            throw new WireError('validation_failed', 422, 'Unknown tariff feature key.');
        }

        $overrideAction = OverrideAction::from($action);
        $subject = new Ref('flexcrm', 'account', $accountId);
        $actor = new Ref('flexcrm', 'service', $actorId);
        $evidence = new Ref('flexcrm', 'operation', $operationId);
        $input = SetOverride::input(
            $subject, $featureId, $overrideAction, $from, $until, $actor, $evidence,
            assignmentId: $assignmentId, value: $value,
        );
        $proof = new AdminProof(
            $actor, $actor, $this->spaceId, SetOverride::ACTION, $overrideKey, $operationId,
            AdminProof::digest($actor, $actor, $this->spaceId, SetOverride::ACTION, $overrideKey, $operationId, $revision, $input),
            CommandJournal::now($db)->modify('+30 seconds'),
        );
        $result = $this->overrides->set(
            $accountId, $overrideKey, $featureId, $overrideAction, $from, $until, $revision, $operationId,
            $proof, $actor, $evidence, $assignmentId, $value,
        );

        return $result->resultRef ?? throw new WireError('entitlement_command_rejected', 409, 'Tariffler rejected the override command.');
    }

    public function revokeOverride(
        string $accountId,
        string $overrideKey,
        DateTimeImmutable $from,
        ?DateTimeImmutable $until,
        int $revision,
        string $operationId,
        string $actorId,
        string $reason,
    ): string {
        $db = $this->database->verified();
        $actor = new Ref('flexcrm', 'service', $actorId);
        $evidence = new Ref('flexcrm', 'operation', $operationId);
        $input = SetOverride::revocationInput($from, $until, $reason, $evidence);
        $proof = new AdminProof(
            $actor, $actor, $this->spaceId, SetOverride::REVOKE_ACTION, $overrideKey, $operationId,
            AdminProof::digest($actor, $actor, $this->spaceId, SetOverride::REVOKE_ACTION, $overrideKey, $operationId, $revision, $input),
            CommandJournal::now($db)->modify('+30 seconds'),
        );
        $result = $this->overrides->revoke(
            $accountId, $overrideKey, $from, $until, $revision, $operationId, $proof, $reason, $evidence,
        );

        return $result->resultRef ?? throw new WireError('entitlement_command_rejected', 409, 'Tariffler rejected the override revocation.');
    }
}
