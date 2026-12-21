<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sites\Application\Queries;

use FlexCrm\Modules\Sites\Infrastructure\Repositories\AcceptFormSubmissionRepository;
use FlexCrm\Modules\Sites\Presentation\Http\VerifiedPublicSiteHost;
use FlexCrm\Sdk\Attributes\Operation;
use Illuminate\Database\ConnectionInterface;

#[Operation(id: 'sites.forms.receipt', transactional: false, summary: 'Read opaque public form submission receipt status.')]
final readonly class ReadPublicFormReceiptQuery
{
    public function __construct(private AcceptFormSubmissionRepository $repository) {}

    /**
     * @return array{receipt: string, status: string}
     */
    public function execute(
        VerifiedPublicSiteHost $verifiedHost,
        string $receipt,
        string $sessionToken,
        ?ConnectionInterface $db = null,
    ): array {
        return $this->repository->readReceipt($verifiedHost, $receipt, $sessionToken, $db);
    }
}
