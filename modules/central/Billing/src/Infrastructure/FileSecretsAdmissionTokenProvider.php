<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Billing\Infrastructure;

use Billium\Core\Contracts\Runtime\FinancialSessionAdmission;
use Billium\Core\Data\Runtime\FinancialAdmissionToken;
use Closure;
use FlexChassis\Runtime\FileSecrets;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexCrm\Modules\Billing\Contracts\FinancialAdmission;
use FlexCrm\Modules\Billing\Contracts\RlsContextScope;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Billing\Domain\Problems\BillingProblems;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use JsonException;
use LogicException;
use RuntimeException;
use stdClass;

final class FileSecretsAdmissionTokenProvider implements FinancialAdmission, FinancialSessionAdmission
{
    private ?FinancialAdmissionToken $token = null;

    public function __construct(
        private readonly DatabaseManager $databases,
        private readonly RlsContextScope $scope,
        private readonly string $directory = '/run/secrets/central',
    ) {}

    public function readClaims(): array
    {
        BilliumOperationRunnerAdapter::assertRoot($this->databases);
        try {
            $raw = (new FileSecrets($this->directory))->read('financial-admission.json');
            (new JcsCanonicalizer())->canonicalize($raw, zeroFloat: true);
            $claims = json_decode($raw, false, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException|RuntimeException) {
            // Parser errors can contain input data from the mounted secret.
            throw BillingProblems::admissionDenied('Financial admission mount is missing or invalid.');
        }

        if (!$claims instanceof stdClass) {
            throw BillingProblems::admissionDenied('Financial admission claims must be an object.');
        }

        return get_object_vars($claims);
    }

    public function currentAnchor(
        string $installationRef,
        string $sellerRef,
        string $environment,
        ?string $intentOwnerNamespace,
    ): array {
        return $this->scope->read(
            $installationRef,
            $sellerRef,
            $environment,
            $intentOwnerNamespace,
            static fn (Connection $db): array => (array) $db->selectOne(
                <<<'SQL'
                    SELECT installation_ref AS "installationRef",
                           external_owner_session_ref AS "ownerSessionRef",
                           deployment_generation AS "deploymentGeneration",
                           external_attachment_generation AS "attachmentGeneration",
                           authority_epoch AS "authorityEpoch",
                           state
                      FROM billing.billium_financial_session
                     WHERE installation_ref = ?
                     ORDER BY epoch DESC
                     LIMIT 1
                    SQL,
                [$installationRef],
                false,
            ),
        );
    }

    public function currentToken(string $installationRef): ?FinancialAdmissionToken
    {
        return $this->token?->installationRef === $installationRef ? $this->token : null;
    }

    public function withToken(FinancialAdmissionToken $token, Closure $work): mixed
    {
        if ($this->token !== null) {
            throw new LogicException('Financial admission is already in use by a root operation.');
        }
        $this->token = $token;
        try {
            return $work();
        } finally {
            $this->token = null;
        }
    }
}
