<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Contracts;

use FlexCrm\Modules\Sales\Application\Dtos\ReceiveSiteRequestInput;
use Illuminate\Database\ConnectionInterface;

/**
 * In-cell port owned by Sales for accepting projected site form submissions from Sites.
 */
interface ReceiveSiteRequest
{
    /**
     * @return array{
     *   requestId: string,
     *   pipelineId: string,
     *   stageId: string,
     *   status: string,
     *   sourceRef: string,
     *   replayed: bool,
     *   duplicateAction: string
     * }
     */
    public function receive(ReceiveSiteRequestInput $input, ?ConnectionInterface $db = null): array;
}
