<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Domain\Acl;

use Illuminate\Support\Str;
use InvalidArgumentException;
use stdClass;

final readonly class EntityAclSnapshot
{
    /** @param list<array{subject_type: string, subject_id: string, vaulter_role: string}> $entries */
    private function __construct(public int $epoch, public array $entries) {}

    public static function fromWire(stdClass $data, int $minimumEpoch): self
    {
        $epoch = $data->entity_acl_epoch ?? null;
        $entries = $data->entries ?? null;
        if (!is_int($epoch) || $epoch < max(1, $minimumEpoch) || $epoch > 9_007_199_254_740_991
            || !is_array($entries) || !array_is_list($entries)) {
            throw new InvalidArgumentException('Malformed or stale CRM entity ACL snapshot.');
        }

        $subjects = [];
        foreach ($entries as $entry) {
            $type = match ($entry->subject_type ?? null) {
                'user' => 'org_user',
                'role' => 'acc_role',
                'department' => 'org_department',
                default => null,
            };
            $id = $entry->subject_id ?? null;
            $role = $entry->role_key ?? null;
            if ($type === null || !is_string($id) || !Str::isUuid($id)
                || !in_array($role, ['previewer', 'reader', 'commenter', 'writer', 'organizer', 'owner'], true)
                || isset($subjects[$type.':'.$id])) {
                throw new InvalidArgumentException('Unsupported or duplicate CRM ACL entry.');
            }
            $subjects[$type.':'.$id] = ['subject_type' => $type, 'subject_id' => $id, 'vaulter_role' => $role];
        }

        return new self($epoch, array_values($subjects));
    }
}
