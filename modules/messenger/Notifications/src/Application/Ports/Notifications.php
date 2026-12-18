<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Notifications\Application\Ports;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\Notifications\Application\Dtos\ReadActionInboxInput;
use FlexCrm\Modules\Notifications\Domain\NotificationInput;
use stdClass;

interface Notifications
{
    public function stage(?string $company, NotificationInput $input, bool $publishRealtime = true): bool;

    /**
     * Insert one fan-out batch. Callers already hold the transaction, so per-row
     * inserts cannot commit independently and must not round-trip once per recipient.
     *
     * @param list<NotificationInput> $items
     */
    public function stageBatch(?string $company, array $items, bool $publishRealtime = true): int;

    public function inbox(ScopeContext $scope, ?string $before, bool $unreadOnly): array;

    public function inboxPage(ScopeContext $scope, ReadActionInboxInput $input): array;

    public function inboxEntry(ScopeContext $scope, string $id): ?stdClass;

    /** Return null for an ID outside the recipient's active company. */
    public function markInboxRead(ScopeContext $scope, ?string $id): ?int;

    public function markRead(ScopeContext $scope, ?string $id): int;

    public function preferences(ScopeContext $scope): array;

    public function savePreference(ScopeContext $scope, string $category, string $mode, ?array $quiet): void;

    public function dueDigest(ScopeContext $scope): array;

    public function markEmailed(ScopeContext $scope, array $items): int;
}
