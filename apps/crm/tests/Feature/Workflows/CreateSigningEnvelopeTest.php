<?php

declare(strict_types=1);

namespace FlexCrm\Tests\CrmCore\Feature\Workflows;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Workflows\Application\Actions\SaveSigningProfileInput;
use FlexCrm\Modules\Workflows\Application\Dtos\CreateSigningEnvelopeInput;
use PHPUnit\Framework\TestCase;

final class CreateSigningEnvelopeTest extends TestCase
{
    public function test_envelope_input_enforces_quadruple_party_uniqueness_and_canonical_order(): void
    {
        $input = new CreateSigningEnvelopeInput(
            workflowInstanceId: '00000000-0000-4000-8000-000000000001',
            legalEntityRef: '00000000-0000-7000-8000-000000000057',
            nodeId: '00000000-0000-7000-8000-000000000013',
            revisionKind: 'file',
            revisionRef: '00000000-0000-7000-8000-000000000024',
            digest: '1abf0a9d14366178df9d1837ce412e8ab8f63f3900ae9b665a8ebf7d51e562a3',
            routeVersion: 2,
            parties: [
                ['identityRef' => '00000000-0000-4000-8000-000000000004', 'ordinal' => 2, 'authorityRef' => 'counterparty'],
                ['identityRef' => '00000000-0000-4000-8000-000000000003', 'ordinal' => 1, 'authorityRef' => 'company-rep', 'required' => true],
            ],
            subjectRef: ['kind' => 'contract', 'id' => '00000000-0000-4000-8000-000000000002'],
        );

        $canonical = $input->canonicalPayload();
        self::assertSame(1, $canonical['parties'][0]['ordinal']);
        self::assertSame(2, $canonical['parties'][1]['ordinal']);
        self::assertSame('00000000-0000-7000-8000-000000000024', $canonical['revisionRef']);

        // Duplicate (ordinal, identityRef) must be rejected.
        try {
            new CreateSigningEnvelopeInput(
                workflowInstanceId: '00000000-0000-4000-8000-000000000001',
                legalEntityRef: '00000000-0000-7000-8000-000000000057',
                nodeId: '00000000-0000-7000-8000-000000000013',
                revisionKind: 'file',
                revisionRef: '00000000-0000-7000-8000-000000000024',
                digest: '1abf0a9d14366178df9d1837ce412e8ab8f63f3900ae9b665a8ebf7d51e562a3',
                routeVersion: 2,
                parties: [
                    ['identityRef' => '00000000-0000-4000-8000-000000000003', 'ordinal' => 1, 'authorityRef' => 'a'],
                    ['identityRef' => '00000000-0000-4000-8000-000000000003', 'ordinal' => 1, 'authorityRef' => 'b'],
                ],
                subjectRef: ['kind' => 'contract', 'id' => '00000000-0000-4000-8000-000000000002'],
            );
            self::fail('Expected duplicate party pair to throw DomainProblem.');
        } catch (DomainProblem $problem) {
            self::assertSame(422, $problem->httpStatus());
        }

        // More than 20 parties must be rejected.
        $tooMany = [];
        for ($i = 1; $i <= 21; $i++) {
            $tooMany[] = [
                'identityRef' => sprintf('00000000-0000-4000-8000-%012d', $i),
                'ordinal' => $i,
                'authorityRef' => 'rep',
            ];
        }
        try {
            new CreateSigningEnvelopeInput(
                workflowInstanceId: '00000000-0000-4000-8000-000000000001',
                legalEntityRef: '00000000-0000-7000-8000-000000000057',
                nodeId: '00000000-0000-7000-8000-000000000013',
                revisionKind: 'file',
                revisionRef: '00000000-0000-7000-8000-000000000024',
                digest: '1abf0a9d14366178df9d1837ce412e8ab8f63f3900ae9b665a8ebf7d51e562a3',
                routeVersion: 2,
                parties: $tooMany,
                subjectRef: ['kind' => 'contract', 'id' => '00000000-0000-4000-8000-000000000002'],
            );
            self::fail('Expected >20 parties to throw DomainProblem.');
        } catch (DomainProblem $problem) {
            self::assertSame(422, $problem->httpStatus());
        }
    }

    public function test_profile_input_rejects_live_providers_fail_closed(): void
    {
        $valid = new SaveSigningProfileInput(
            legalEntityRef: '00000000-0000-7000-8000-000000000057',
            provider: 'simulator',
            simulatorScenario: 'contract-sequential',
            validFrom: '2026-12-17T00:00:00+04:00',
            expectedVersion: 0,
        );
        self::assertSame('simulator', $valid->provider);

        try {
            new SaveSigningProfileInput(
                legalEntityRef: '00000000-0000-7000-8000-000000000057',
                provider: 'goskey-live',
                simulatorScenario: 'contract-sequential',
                validFrom: '2026-12-17T00:00:00+04:00',
                expectedVersion: 0,
            );
            self::fail('Expected non-simulator provider to throw DomainProblem.');
        } catch (DomainProblem $problem) {
            self::assertSame(422, $problem->httpStatus());
        }
    }
}
