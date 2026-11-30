<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Infrastructure\Snapshot;

use DateTimeImmutable;
use FlexChassis\Wire\WireError;
use Illuminate\Database\PostgresConnection;
use LogicException;
use Tariffler\Core\Catalog\AssignPlan;
use Tariffler\Core\Catalog\SetOverride;
use Tariffler\Core\Data\AdminProof;
use Tariffler\Core\Data\CatalogResult;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Enums\OverrideAction;
use Tariffler\Core\Storage\CatalogStore;
use Tariffler\Core\Storage\CommandJournal;

final readonly class TarifflerAssignmentCommands
{
    public function __construct(private AssignPlan $assignments, private SetOverride $overrides, private CatalogStore $catalog) {}

    public function assign(
        PostgresConnection $db, string $space, string $account, string $key, string $slot, string $version,
        DateTimeImmutable $from, int $priority, int $revision, string $operation, Ref $actor, Ref $source,
    ): string {
        $subject = new Ref('flexcrm', 'account', $account);
        $evidence = new Ref('flexcrm', 'operation', $operation);
        $input = AssignPlan::input($version, $subject, $from, null, $evidence, slot: $slot, priority: $priority);
        $proof = $this->proof($db, $actor, $source, $space, AssignPlan::ACTION, $key, $operation, $revision, $input);

        return $this->applied($this->assignments->assign(
            $space, $key, $version, $subject, $from, null, $revision, $operation, $proof, $evidence, slot: $slot, priority: $priority,
        ));
    }

    public function override(
        PostgresConnection $db, string $space, string $account, string $key, string $feature, string $assignment,
        DateTimeImmutable $from, ?string $limit, string $operation, Ref $actor, Ref $source,
    ): void {
        $subject = new Ref('flexcrm', 'account', $account);
        $evidence = new Ref('flexcrm', 'operation', $operation);
        $action = OverrideAction::ReplaceRule;
        $value = ['rule_state' => $limit === null ? 'unlimited' : 'limited', 'limit_minor' => $limit];
        $input = SetOverride::input($subject, $feature, $action, $from, null, $source, $evidence, assignmentId: $assignment, value: $value);
        $proof = $this->proof($db, $actor, $source, $space, SetOverride::ACTION, $key, $operation, 0, $input);

        $this->applied($this->overrides->override(
            $space, $key, $subject, $feature, $action, $from, null, 0, $operation, $proof, $source, $evidence,
            assignmentId: $assignment, value: $value,
        ));
    }

    public function revoke(
        PostgresConnection $db, string $space, string $key, DateTimeImmutable $from, int $revision, string $operation,
        Ref $actor, Ref $source, string $reason, bool $override = false,
    ): void {
        $evidence = new Ref('flexcrm', 'operation', $operation);
        $action = $override ? SetOverride::REVOKE_ACTION : AssignPlan::REVOKE_ACTION;
        $input = AssignPlan::revocationInput($from, null, $reason, $evidence);
        $proof = $this->proof($db, $actor, $source, $space, $action, $key, $operation, $revision, $input);
        $command = $override ? $this->overrides : $this->assignments;

        $this->applied($command->revoke($space, $key, $from, null, $revision, $operation, $proof, $reason, $evidence));
    }

    private function proof(
        PostgresConnection $db, Ref $actor, Ref $source, string $space, string $action, string $key,
        string $operation, int $revision, array $input,
    ): AdminProof {
        if ($db->transactionLevel() === 0 || $this->catalog->connection() !== $db) {
            throw new LogicException('Tariffler assignments must use the verified policy transaction.');
        }
        $digest = AdminProof::digest($actor, $source, $space, $action, $key, $operation, $revision, $input);

        return new AdminProof($actor, $source, $space, $action, $key, $operation, $digest, CommandJournal::now($db)->modify('+30 seconds'));
    }

    private function applied(CatalogResult $result): string
    {
        return $result->resultRef ?? throw new WireError('entitlement_command_rejected', 409, 'Tariffler rejected the entitlement command.');
    }
}
