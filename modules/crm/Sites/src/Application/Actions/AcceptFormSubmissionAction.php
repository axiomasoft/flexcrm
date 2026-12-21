<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sites\Application\Actions;

use FlexCrm\Modules\Sites\Application\Dtos\AcceptFormSubmissionInput;
use FlexCrm\Modules\Sites\Infrastructure\Repositories\AcceptFormSubmissionRepository;
use FlexCrm\Modules\Sites\Presentation\Http\VerifiedPublicSiteHost;
use FlexCrm\Sdk\Attributes\Operation;
use Illuminate\Database\ConnectionInterface;

#[Operation(id: 'sites.forms.submit', transactional: false, summary: 'Accept a public site form submission and issue an opaque receipt.')]
final readonly class AcceptFormSubmissionAction
{
    public function __construct(private AcceptFormSubmissionRepository $repository) {}

    /**
     * @return array{
     *   receipt: string,
     *   status: string,
     *   statusUrl: string,
     *   replayed: bool,
     *   intent: ?array<string, mixed>
     * }
     */
    public function execute(
        VerifiedPublicSiteHost $verifiedHost,
        AcceptFormSubmissionInput $input,
        ?ConnectionInterface $db = null,
    ): array {
        return $this->repository->accept($verifiedHost, $input, $db);
    }
}
