<?php

declare(strict_types=1);

namespace FlexCrm\Tests\Files\Feature\DocumentVault;

use FlexChassis\Wire\WireError;
use FlexCrm\Modules\DocumentVault\Presentation\Wire\GrantSiteReleaseMediaWireHandler;
use PHPUnit\Framework\TestCase;

final class GrantSiteReleaseMediaTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        if (!class_exists(GrantSiteReleaseMediaWireHandler::class)) {
            require_once dirname(__DIR__, 5).'/modules/files/DocumentVault/src/Presentation/Wire/GrantSiteReleaseMediaWireHandler.php';
        }
    }

    private string $companyId = '01950000-0000-7000-8000-000000000811';
    private string $otherCompanyId = '01950000-0000-7000-8000-000000000812';
    private string $siteId = '01950000-0000-7000-8000-000000000901';
    private string $operationId = '01950000-0000-7000-8000-000000000991';
    private string $nodeId = '01950000-0000-7000-8000-000000000841';
    private string $revisionId = '01950000-0000-7000-8000-000000000851';

    public function testGrantsOpaquePublicCopyKeyForVerifiedScopeAndActiveRevision(): void
    {
        $handler = new GrantSiteReleaseMediaWireHandler(
            null,
            fn (string $companyId, string $nodeId, string $revisionId): ?array => $companyId === $this->companyId
                && $nodeId === $this->nodeId
                && $revisionId === $this->revisionId
                ? ['active' => true, 'digest' => str_repeat('a', 64), 'revoked' => false]
                : null,
        );

        $result = $handler->grant(
            [
                'companyId' => $this->companyId,
                'siteRef' => $this->siteId,
                'releaseOperationId' => $this->operationId,
                'nodeId' => $this->nodeId,
                'revisionId' => $this->revisionId,
            ],
            [
                'caller' => 'crm',
                'audience' => 'files',
                'companyId' => $this->companyId,
                'expiresAtUnixMs' => 2_000_000_000_000,
                'nowUnixMs' => 1_700_000_000_000,
            ],
        );

        self::assertSame('granted', $result['status']);
        self::assertStringStartsWith('grt_', $result['grantId']);
        self::assertStringStartsWith('pub_', $result['publicCopyKey']);
        self::assertStringNotContainsString('/api/v1/files/', $result['publicCopyKey']);
        self::assertSame(str_repeat('a', 64), $result['digest']);
    }

    public function testRejectsWrongAudienceExpiredGrantCompanyMismatchAndRevokedMedia(): void
    {
        $handler = new GrantSiteReleaseMediaWireHandler(
            null,
            fn (string $companyId, string $nodeId, string $revisionId): ?array => [
                'active' => true,
                'digest' => str_repeat('b', 64),
                'revoked' => true,
            ],
        );

        $payload = [
            'companyId' => $this->companyId,
            'siteRef' => $this->siteId,
            'releaseOperationId' => $this->operationId,
            'nodeId' => $this->nodeId,
            'revisionId' => $this->revisionId,
        ];

        // Wrong audience
        try {
            $handler->grant($payload, [
                'caller' => 'crm',
                'audience' => 'messenger',
                'companyId' => $this->companyId,
                'expiresAtUnixMs' => 2_000_000_000_000,
                'nowUnixMs' => 1_700_000_000_000,
            ]);
            self::fail('Expected invalid_audience');
        } catch (WireError $error) {
            self::assertSame(403, $error->status);
            self::assertSame('invalid_audience', $error->errorCode);
        }

        // Expired grant
        try {
            $handler->grant($payload, [
                'caller' => 'crm',
                'audience' => 'files',
                'companyId' => $this->companyId,
                'expiresAtUnixMs' => 1_600_000_000_000,
                'nowUnixMs' => 1_700_000_000_000,
            ]);
            self::fail('Expected grant_expired');
        } catch (WireError $error) {
            self::assertSame(403, $error->status);
            self::assertSame('grant_expired', $error->errorCode);
        }

        // Company mismatch
        try {
            $handler->grant($payload, [
                'caller' => 'crm',
                'audience' => 'files',
                'companyId' => $this->otherCompanyId,
                'expiresAtUnixMs' => 2_000_000_000_000,
                'nowUnixMs' => 1_700_000_000_000,
            ]);
            self::fail('Expected company_scope_mismatch');
        } catch (WireError $error) {
            self::assertSame(403, $error->status);
            self::assertSame('company_scope_mismatch', $error->errorCode);
        }

        // Revoked revision
        try {
            $handler->grant($payload, [
                'caller' => 'crm',
                'audience' => 'files',
                'companyId' => $this->companyId,
                'expiresAtUnixMs' => 2_000_000_000_000,
                'nowUnixMs' => 1_700_000_000_000,
            ]);
            self::fail('Expected media_grant_revoked');
        } catch (WireError $error) {
            self::assertSame(403, $error->status);
            self::assertSame('media_grant_revoked', $error->errorCode);
        }
    }
}
