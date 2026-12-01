<?php

declare(strict_types=1);

namespace FlexCrm\Sdk\Attributes;

use Attribute;

enum HttpMethod: string
{
    case Get = 'GET';
    case Post = 'POST';
    case Put = 'PUT';
    case Patch = 'PATCH';
    case Delete = 'DELETE';
}

enum IdempotencyPolicy: string
{
    case None = 'none';               // Pure read queries
    case Optional24h = 'optional_24h';
    case Required24h = 'required_24h'; // Mandatory `Idempotency-Key` / `FlexCrm-Idempotency-Key` + `at1:` JCS hash
}

enum HitlPolicy: string
{
    case Never = 'never';                       // Safe reads or non-destructive actions
    case ConditionalOnTaint = 'on_taint';       // Requires 2-phase ticket if Taint Lattice is tainted or external egress
    case AlwaysForAgent = 'always_for_agent';   // Every MCP/Agent invocation requires 2-phase ConfirmationGate ticket
    case AlwaysTwoPerson = 'always_two_person'; // Requires distinct approver even in human UI
}

#[Attribute(Attribute::TARGET_CLASS)]
final readonly class Operation
{
    public function __construct(
        public string $id,
        public string $summary,
        public IdempotencyPolicy $idempotency = IdempotencyPolicy::None,
        public HitlPolicy $hitl = HitlPolicy::Never,
        public string $version = 'v1',
    ) {}
}

#[Attribute(Attribute::TARGET_CLASS)]
final readonly class ExposeRest
{
    public function __construct(
        public HttpMethod $method,
        public string $path,
        public int $successStatus = 200,
    ) {}
}

#[Attribute(Attribute::TARGET_CLASS)]
final readonly class ExposeWire
{
    /**
     * @param string $path Per-operation path `/internal/v1/<domain>/<resource>/<kebab-action>`
     * @param list<string> $allowedCallers Allowed issuer cells (`central`, `crm`, `files`, `messenger`, `feed`, `ai`)
     */
    public function __construct(
        public string $path,
        public array $allowedCallers,
        public bool $mutation = true,
    ) {}
}

#[Attribute(Attribute::TARGET_CLASS)]
final readonly class ExposeMcp
{
    /**
     * @param string $name Must match `^(?!mcp__)[a-z][a-z0-9_]{2,63}$` (`<domain>_<verb>_<noun>`, ZERO dots!)
     */
    public function __construct(
        public string $name,
        public bool $readOnlyHint = false,
        public bool $destructiveHint = false,
        public bool $idempotentHint = false,
        public bool $openWorldHint = false,
    ) {}
}

#[Attribute(Attribute::TARGET_CLASS | Attribute::IS_REPEATABLE)]
final readonly class RequiresEntitlement
{
    /**
     * @param string $slot Canonical slot `(plan|app|addon|pack):<slug>` (e.g. `plan:base`, `app:construction`)
     * @param string|null $feature Optional 3-segment feature `<domain>.<item>.enabled`
     * @param bool $requiresUserSeat Enforce personal assignment in `access.acc_app_seat_assignments` (no owner bypass!)
     */
    public function __construct(
        public string $slot,
        public ?string $feature = null,
        public bool $requiresUserSeat = false,
    ) {}
}

#[Attribute(Attribute::TARGET_CLASS | Attribute::IS_REPEATABLE)]
final readonly class RequiresPermission
{
    /**
     * @param string $permission Canonical 3-segment key `<domain>.<resource>.<action>` (e.g. `sales.deal.move_stage`)
     */
    public function __construct(
        public string $permission,
        public ?string $resourceParam = null,
    ) {}
}

#[Attribute(Attribute::TARGET_PROPERTY | Attribute::TARGET_PARAMETER)]
final readonly class FromRoute
{
    public function __construct(public ?string $name = null) {}
}

#[Attribute(Attribute::TARGET_PROPERTY | Attribute::TARGET_PARAMETER)]
final readonly class FromQuery
{
    public function __construct(public ?string $name = null) {}
}
