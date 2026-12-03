<?php

declare(strict_types=1);

namespace FlexCrm\Modules\EntityDirectory\Application\Dto;

final readonly class EntityAccessDecisionItemDto
{
    /**
     * @param list<string> $allowed_actions
     */
    public function __construct(
        public string $type,
        public string $id,
        public bool $visible,
        public array $allowed_actions,
        public ?int $acl_version,
        public ?string $lifecycle_state,
        public ?string $principal_group_urn,
    ) {}

    /**
     * @param array{type: string, id: string, visible: bool, allowed_actions: list<string>, acl_version: ?int, lifecycle_state: ?string, principal_group_urn: ?string} $payload
     */
    #[\NoDiscard]
    public static function fromArray(array $payload): self
    {
        return new self(
            type: $payload['type'],
            id: $payload['id'],
            visible: $payload['visible'],
            allowed_actions: $payload['allowed_actions'],
            acl_version: $payload['acl_version'],
            lifecycle_state: $payload['lifecycle_state'],
            principal_group_urn: $payload['principal_group_urn'],
        );
    }

    /**
     * @return array{type: string, id: string, visible: bool, allowed_actions: list<string>, acl_version: ?int, lifecycle_state: ?string, principal_group_urn: ?string}
     */
    #[\NoDiscard]
    public function toArray(): array
    {
        return [
            'type' => $this->type,
            'id' => $this->id,
            'visible' => $this->visible,
            'allowed_actions' => $this->allowed_actions,
            'acl_version' => $this->acl_version,
            'lifecycle_state' => $this->lifecycle_state,
            'principal_group_urn' => $this->principal_group_urn,
        ];
    }
}
