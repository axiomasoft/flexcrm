<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Application\Queries;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Calendar\Domain\Contracts\ResourceBookingRepository;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\ExposeWire;
use FlexCrm\Sdk\Attributes\FromQuery;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

final readonly class ListBookableResourcesInput
{
    public function __construct(
        #[FromQuery('kind')]
        public ?string $kind = null,
    ) {}
}

final readonly class BookableResourceItem
{
    public function __construct(
        public string $resourceId,
        public string $calendarId,
        public string $kind,
        public string $code,
        public string $title,
        public int $capacity,
        public int $bookingWindowDays,
    ) {}
}

final readonly class ListBookableResourcesOutput
{
    /**
     * @param list<BookableResourceItem> $items
     */
    public function __construct(
        public array $items,
    ) {}
}

#[Operation(
    id: 'calendar.resources.list',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    summary: 'List bookable meeting rooms, equipment, and vehicles',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/calendar/resources')]
#[ExposeWire(path: '/internal/v1/calendar/resources/list', allowedCallers: ['crm', 'ai'], mutation: false)]
#[ExposeMcp(
    name: 'calendar_list_resources',
    description: 'List bookable meeting rooms, equipment, and vehicles in the active company.',
    readOnlyHint: true,
    destructiveHint: false,
    idempotentHint: true,
)]
#[RequiresEntitlement(appSlot: 'plan:base', featureKey: 'calendar.resource_booking.enabled')]
#[RequiresPermission('calendar.resource.view')]
final readonly class ListBookableResourcesQuery
{
    public function __construct(
        private ResourceBookingRepository $bookings,
    ) {}

    #[\NoDiscard]
    public function execute(ListBookableResourcesInput $in, OperationContext $ctx): ListBookableResourcesOutput
    {
        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'calendar.active_company_required',
            detail: 'Listing resources requires an active company.',
        );

        $rows = $this->bookings->listResources($companyId, $in->kind);
        $items = [];
        foreach ($rows as $res) {
            $items[] = new BookableResourceItem(
                resourceId: $res->id,
                calendarId: $res->calendarId,
                kind: $res->kind,
                code: $res->code,
                title: $res->title,
                capacity: $res->capacity,
                bookingWindowDays: $res->bookingWindowDays,
            );
        }

        return new ListBookableResourcesOutput($items);
    }
}
