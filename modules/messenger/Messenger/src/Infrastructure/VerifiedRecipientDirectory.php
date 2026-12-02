<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Infrastructure;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexChassis\Wire\Signing\WireContext;
use FlexChassis\Wire\WireOperation;
use FlexChassis\Wire\WireOutcome;
use FlexCrm\Modules\Messenger\Application\Ports\RecipientDirectory;
use FlexCrm\Modules\Messenger\Domain\MessengerAccess;
use FlexCrm\Modules\Messenger\Infrastructure\Media\MessengerWireClient;
use Illuminate\Support\Str;

final readonly class VerifiedRecipientDirectory implements RecipientDirectory
{
    public function __construct(private MessengerWireClient $wire) {}

    public function companies(MessengerAccess $access, string $recipientId): array
    {
        if (array_key_exists($recipientId, $access->recipientCompanies)) {
            return $access->recipientCompanies[$recipientId];
        }

        $result = $this->wire->call(
            $access, 'crm', new WireOperation('crm.org.get_user_org_context', 'POST', '/internal/v1/org/get-user-context', mutation: false),
            (string) Str::uuid7(), null, ['user_id' => $recipientId],
        );
        if ($result->status === 404 || $result->status === 403) {
            return [];
        }
        if ($result->outcome !== WireOutcome::Applied || $result->status !== 200 || $result->data === null) {
            throw new DomainProblem(ProblemCategory::Unavailable, 'messenger.recipient_directory_unavailable', 'Recipient directory is unavailable.', legacyCode: 'recipient_directory_unavailable');
        }
        if (($result->data->status ?? null) !== 'active') {
            return [];
        }

        $companies = $result->data->company_ids ?? null;
        if (!is_array($companies) || !array_is_list($companies) || ($result->data->org_epoch ?? null) !== $access->wireClaims['org_epoch']) {
            throw new DomainProblem(ProblemCategory::Unavailable, 'messenger.recipient_directory_unavailable', 'Recipient directory is unavailable.', legacyCode: 'recipient_directory_unavailable');
        }
        foreach ($companies as $company) {
            if (!is_string($company) || preg_match(WireContext::UUID_V7, $company) !== 1) {
                throw new DomainProblem(ProblemCategory::Unavailable, 'messenger.recipient_directory_unavailable', 'Recipient directory is unavailable.', legacyCode: 'recipient_directory_unavailable');
            }
        }

        return $companies;
    }
}
