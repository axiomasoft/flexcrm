<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Application\Actions;

use FlexCrm\Modules\Access\Application\AccessExplainService;
use FlexCrm\Modules\Access\Application\Data\AccessEvaluationContext;
use FlexCrm\Modules\Access\Application\Dtos\ExplainObjectAccessInput;
use FlexCrm\Modules\Access\Application\Ports\AccessAuthorityQuery;
use FlexCrm\Modules\Access\Application\Ports\ActiveRoleSessionRepository;
use FlexCrm\Modules\Access\Application\Services\ActiveRoleSelectionPolicy;
use FlexCrm\Modules\Access\Application\Services\PolicySnapshotVerifier;
use FlexCrm\Modules\Access\Application\Services\ResourceGrantMatcher;
use FlexCrm\Modules\Access\Contracts\AccessPipeline;
use FlexCrm\Modules\Access\Contracts\FieldPolicyMode;
use FlexCrm\Modules\Access\Domain\Problems\AccessControlProblems;
use FlexCrm\Modules\Access\Infrastructure\Repositories\ExplainObjectAccessRepository;

final readonly class ExplainObjectAccessAction
{
    public function __construct(
        private AccessPipeline $pipeline,
        private AccessAuthorityQuery $authority,
        private ActiveRoleSessionRepository $sessions,
        private PolicySnapshotVerifier $policies,
        private ExplainObjectAccessRepository $repository,
    ) {}

    public function execute(ExplainObjectAccessInput $input, AccessEvaluationContext $actor, array $principal): array
    {
        $auth = $this->pipeline->prepare('access.audit.explain', ['scope', 'origin', 'expires_at', 'granted_by_principal_id']);
        $roles = $this->pipeline->prepare('access.role.view', ['id']);
        if (!$roles->fields->mode('id')->covers(FieldPolicyMode::ReadOnly) || $roles->activeRoleId !== $auth->activeRoleId
            || $roles->roleRevision !== $auth->roleRevision || $roles->companyId !== $auth->companyId) {
            throw AccessControlProblems::fromCode('resource_not_found', 404);
        }
        $snapshot = $this->pipeline->execute($auth, fn (object $db) =>
            $this->authority->fetchPolicySnapshot($db, $actor->accountId));
        $features = $this->policies->verifyForRead($actor, $snapshot)->features;

        return $this->pipeline->execute($auth, function (object $db) use ($auth, $actor, $principal, $input, $snapshot, $features): array {
            $session = array_slice($principal, 0, 5);
            $state = $this->authority->fetchActiveRoleState($db, $actor, $session);
            if ($state === null || $this->authority->assertBoundConnection($actor, 150) !== $db) {
                throw AccessControlProblems::fromCode('authorization_changed', 409);
            }
            $check = $input->check;
            $read = (ResourceGrantMatcher::RESOURCE_CAPABILITIES[$check['resource_type']] ?? '').'view';
            $matrix = array_intersect_key($this->authority->fetchRoleMatrix($db, $actor->activeRoleId), array_flip($principal[5]));
            $this->repository->assertVisible($db, $actor, $state->department_id, $matrix, 'org.member.view', 'org_user', $input->subject);
            $this->repository->assertVisible($db, $actor, $state->department_id, $matrix, $read, $check['resource_type'], $check['resource_id']);
            $subject = $this->repository->subject($db, $auth, $input->subject);
            $role = $this->repository->role($db, $auth, $input->role);
            $target = $this->repository->context($actor, $subject, $role);
            $grant = $this->authority->fetchRoleMatrix($db, $input->role)[$check['capability']] ?? null;
            $reason = ResourceGrantMatcher::denyReason($features, true, $check, $grant);
            if ($subject->seat_state === 'frozen_over_quota' && $grant !== null && !ResourceGrantMatcher::isReadAction($grant['action'])) {
                $reason = 'rbac_denied';
            }
            // Never disclose whether an inaccessible field exists, or which private ACL rejected a request.
            if ($check['field'] !== null && ResourceGrantMatcher::denyReason($features, true, ['capability' => $read] + $check, $matrix[$read]) !== null) {
                $reason = 'rbac_denied';
            }
            $basis = null;
            if ($reason === null) {
                $available = array_filter(
                    $this->sessions->listAssignableRoles($db, $auth->companyId, $input->subject, true),
                    static fn (object $choice): bool => $choice->id === $input->role,
                );
                if ($available !== []) {
                    $selected = $input->subject === $auth->actorId && $input->role === $auth->activeRoleId
                        ? $auth->assignmentId
                        : ActiveRoleSelectionPolicy::targetRole($available, $input->role)->assignment_id;
                    $assignment = $this->repository->assigned($db, $auth, $input->subject, $input->role, $selected);
                    if ($assignment !== null && $this->repository->matches($db, $target, $assignment->department_id, $check, $grant)) {
                        $basis = $assignment;
                    }
                }
                $reason = $basis === null ? 'rbac_denied' : null;
            }
            if ($snapshot != $this->authority->fetchPolicySnapshot($db, $actor->accountId)
                || $subject != $this->repository->subject($db, $auth, $input->subject)
                || $state != $this->authority->fetchActiveRoleState($db, $actor, $session)) {
                throw AccessControlProblems::fromCode('authorization_changed', 409);
            }
            $result = AccessExplainService::trace($reason);
            if ($basis !== null) {
                if ($auth->fields->mode('scope')->covers(FieldPolicyMode::ReadOnly)) {
                    $result['scope'] = ResourceGrantMatcher::effectiveScope($grant['data_scope'], $target->companyMode);
                }
                foreach (['origin', 'expires_at', 'granted_by_principal_id'] as $name) {
                    if ($name === 'granted_by_principal_id' && !in_array($basis->$name, [$actor->actorId, $input->subject], true)) {
                        continue;
                    }
                    if ($auth->fields->mode($name)->covers(FieldPolicyMode::ReadOnly)) {
                        $result[$name] = $basis->$name;
                    }
                }
            }

            return $result;
        });
    }
}
