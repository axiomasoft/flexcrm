<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Application\Actions;

use FlexCrm\Modules\Sales\Application\Dtos\ReceiveSiteRequestInput;
use FlexCrm\Modules\Sales\Contracts\ReceiveSiteRequest;
use FlexCrm\Modules\Sales\Infrastructure\Repositories\ReceiveSiteRequestRepository;
use FlexCrm\Sdk\Attributes\Operation;
use Illuminate\Database\ConnectionInterface;

#[Operation(id: 'sales.site_requests.receive', transactional: false, summary: 'Receive projected site form submission into Sales with pre-allocated request UUID.')]
final readonly class ReceiveSiteRequestAction implements ReceiveSiteRequest
{
    public function __construct(private ReceiveSiteRequestRepository $repository) {}

    public function receive(ReceiveSiteRequestInput $input, ?ConnectionInterface $db = null): array
    {
        return $this->repository->persist($input, $db);
    }
}
