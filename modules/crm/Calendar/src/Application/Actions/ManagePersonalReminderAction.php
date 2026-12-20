<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Application\Actions;

use DateTimeImmutable;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\Access\Contracts\AccessPipeline;
use FlexCrm\Modules\Access\Contracts\PreparedAuthorization;
use FlexCrm\Modules\Calendar\Application\Dtos\ManagePersonalReminderInput;
use FlexCrm\Modules\Calendar\Domain\Problems\CalendarProblems;
use FlexCrm\Modules\Calendar\Infrastructure\Repositories\ManagePersonalReminderRepository;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use Illuminate\Database\Connection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Command action handling `calendar.reminders.create`, `calendar.reminders.update`,
 * and `calendar.reminders.cancel` (`POST`/`PATCH`/`DELETE /api/v1/calendar/personal-reminders`).
 */
#[Operation(
    id: 'calendar.reminders.create',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::NONE,
    summary: 'Create, update, or cancel a personal reminder atomically with its wakeup',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/calendar/personal-reminders', successStatus: 201)]
#[RequiresEntitlement(appSlot: 'plan:base', featureKey: 'calendar.core.enabled')]
#[RequiresPermission('calendar.reminder.manage')]
final readonly class ManagePersonalReminderAction
{
    public function __construct(
        private AccessPipeline $access,
        private ManagePersonalReminderRepository $repository,
    ) {}

    public function create(Request $request): JsonResponse
    {
        $input = ManagePersonalReminderInput::forCreate($request);
        $result = $this->executeCreate($input);

        return new JsonResponse($result, 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $input = ManagePersonalReminderInput::forUpdate($request, $id);
        $result = $this->executeUpdate($input);

        return new JsonResponse($result, 200);
    }

    public function cancel(Request $request, string $id): Response
    {
        $input = ManagePersonalReminderInput::forCancel($request, $id);
        $this->executeCancel($input);

        return new Response(status: 204);
    }

    /** @return array<string, mixed> */
    #[\NoDiscard]
    public function executeCreate(ManagePersonalReminderInput $input): array
    {
        $grant = $this->access->prepare('calendar.reminder.manage', ['source', 'tzid', 'remindAt', 'offsetMinutes'], feature: 'calendar.core.enabled');
        $sourceGrants = $this->prepareSourceGrants($input->sourceType);

        return $this->access->execute($grant, function (Connection $db) use ($grant, $input, $sourceGrants): array {
            $replay = $this->repository->fence(
                $db,
                'calendar.reminders.create',
                $input->idempotencyKey,
                $input->digestPayload(),
                $grant->principalId,
            );
            if ($replay !== null) {
                return $replay;
            }

            $now = new DateTimeImmutable();
            $fireAtUtc = $input->remindAtUtc();

            if ($input->sourceType !== null && $input->sourceId !== null) {
                $target = $this->repository->resolveSourceTarget(
                    db: $db,
                    companyId: $grant->companyId,
                    actorId: $grant->actorId,
                    sourceType: $input->sourceType,
                    sourceId: $input->sourceId,
                    occurrenceKey: $input->occurrenceKey,
                    canReadTask: $sourceGrants['task'] !== null,
                    canReadEvent: $sourceGrants['event'] !== null,
                    canReadDeal: $sourceGrants['deal'] !== null,
                    taskDataScope: $sourceGrants['task']?->dataScope,
                );
                if ($input->offsetMinutes !== null) {
                    if ($target['targetUtc'] === null) {
                        throw CalendarProblems::invalid('Referenced source has no date for a relative reminder.');
                    }
                    $fireAtUtc = $target['targetUtc']->setTimestamp(
                        $target['targetUtc']->getTimestamp() - $input->offsetMinutes * 60,
                    );
                }
            }

            if ($fireAtUtc === null || $fireAtUtc <= $now) {
                throw CalendarProblems::invalid('Reminder fire time must be strictly in the future.');
            }

            $created = $this->repository->create($db, $grant->companyId, $grant->actorId, $input, $fireAtUtc);
            $this->repository->storeReceipt(
                $db,
                'calendar.reminders.create',
                $input->idempotencyKey,
                $input->digestPayload(),
                $grant->principalId,
                201,
                $created,
            );

            return $created;
        });
    }

    /** @return array<string, mixed> */
    #[\NoDiscard]
    public function executeUpdate(ManagePersonalReminderInput $input): array
    {
        $grant = $this->access->prepare('calendar.reminder.manage', ['expectedVersion', 'tzid', 'remindAt', 'offsetMinutes'], feature: 'calendar.core.enabled');
        $sourceGrants = $input->offsetMinutes !== null ? $this->prepareSourceGrants(null) : ['task' => null, 'event' => null, 'deal' => null];

        return $this->access->execute($grant, function (Connection $db) use ($grant, $input, $sourceGrants): array {
            $replay = $this->repository->fence(
                $db,
                'calendar.reminders.update',
                $input->idempotencyKey,
                $input->digestPayload(),
                $grant->principalId,
            );
            if ($replay !== null) {
                return $replay;
            }

            $current = $this->repository->lockForOwner($db, $grant->companyId, $grant->actorId, (string) $input->id);
            if ((int) $current->version !== $input->expectedVersion || (string) $current->state !== 'scheduled') {
                throw CalendarProblems::fromCode('version_conflict', 409, 'Personal reminder version conflict.');
            }

            $now = new DateTimeImmutable();
            if ($input->offsetMinutes !== null) {
                if ($current->source_type === null || $current->source_id === null) {
                    throw CalendarProblems::invalid('Relative reminders with offsetMinutes require a source.');
                }
                $target = $this->repository->resolveSourceTarget(
                    db: $db,
                    companyId: $grant->companyId,
                    actorId: $grant->actorId,
                    sourceType: (string) $current->source_type,
                    sourceId: (string) $current->source_id,
                    occurrenceKey: $current->occurrence_key !== null ? (string) $current->occurrence_key : null,
                    canReadTask: $sourceGrants['task'] !== null,
                    canReadEvent: $sourceGrants['event'] !== null,
                    canReadDeal: $sourceGrants['deal'] !== null,
                    taskDataScope: $sourceGrants['task']?->dataScope,
                );
                if ($target['targetUtc'] === null) {
                    throw CalendarProblems::invalid('Referenced source has no date for a relative reminder.');
                }
                $newFireAtUtc = $target['targetUtc']->setTimestamp(
                    $target['targetUtc']->getTimestamp() - $input->offsetMinutes * 60,
                );
            } else {
                $newFireAtUtc = $input->remindAtUtc();
            }

            if ($newFireAtUtc === null || $newFireAtUtc <= $now) {
                throw CalendarProblems::invalid('Reminder fire time must be strictly in the future.');
            }

            $updated = $this->repository->updateLocked(
                $db,
                $grant->companyId,
                $grant->actorId,
                $current,
                (string) $input->tzid,
                $input->offsetMinutes,
                $newFireAtUtc,
            );
            $this->repository->storeReceipt(
                $db,
                'calendar.reminders.update',
                $input->idempotencyKey,
                $input->digestPayload(),
                $grant->principalId,
                200,
                $updated,
            );

            return $updated;
        });
    }

    public function executeCancel(ManagePersonalReminderInput $input): void
    {
        $grant = $this->access->prepare('calendar.reminder.manage', ['expectedVersion'], feature: 'calendar.core.enabled');

        $this->access->execute($grant, function (Connection $db) use ($grant, $input): void {
            $replay = $this->repository->fence(
                $db,
                'calendar.reminders.cancel',
                $input->idempotencyKey,
                $input->digestPayload(),
                $grant->principalId,
            );
            if ($replay !== null) {
                return;
            }

            // Cancelling a personal reminder NEVER requires source access (owner may cancel after losing source access).
            $current = $this->repository->lockForOwner($db, $grant->companyId, $grant->actorId, (string) $input->id);
            if ((int) $current->version !== $input->expectedVersion || (string) $current->state !== 'scheduled') {
                throw CalendarProblems::fromCode('version_conflict', 409, 'Personal reminder version conflict.');
            }

            $this->repository->cancelLocked($db, $grant->companyId, $grant->actorId, $current);
            $this->repository->storeReceipt(
                $db,
                'calendar.reminders.cancel',
                $input->idempotencyKey,
                $input->digestPayload(),
                $grant->principalId,
                204,
                [],
            );
        });
    }

    /**
     * @return array{task: ?PreparedAuthorization, event: ?PreparedAuthorization, deal: ?PreparedAuthorization}
     */
    private function prepareSourceGrants(?string $sourceType): array
    {
        return [
            'task' => ($sourceType === null || $sourceType === 'task') ? $this->tryPrepare('tasks.task.view') : null,
            'event' => ($sourceType === null || $sourceType === 'event') ? $this->tryPrepare('calendar.event.view') : null,
            'deal' => ($sourceType === null || $sourceType === 'deal') ? $this->tryPrepare('crm.deal.view') : null,
        ];
    }

    private function tryPrepare(string $permission): ?PreparedAuthorization
    {
        try {
            return $this->access->prepare($permission, ['id', 'title'], collection: true);
        } catch (DomainProblem|WireError $error) {
            $status = $error instanceof DomainProblem ? $error->httpStatus() : $error->status;
            if ($status === 403) {
                return null;
            }

            throw $error;
        }
    }
}
