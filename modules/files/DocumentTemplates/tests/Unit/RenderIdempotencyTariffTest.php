<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentTemplates\Tests;

use DateTimeImmutable;
use FlexChassis\Runtime\ConnectionHygiene;
use FlexChassis\Runtime\FileSecrets;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexCrm\Modules\DocumentTemplates\Contracts\LegalHoldPolicyDto;
use FlexCrm\Modules\DocumentTemplates\Domain\Render\RenderClaim;
use FlexCrm\Modules\DocumentTemplates\Domain\Render\RenderProblem;
use FlexCrm\Modules\DocumentTemplates\Domain\Template\TemplateEngine;
use FlexCrm\Modules\DocumentTemplates\Domain\Template\TemplateVersion;
use FlexCrm\Modules\DocumentTemplates\Infrastructure\Persistence\Repositories\PgRenderLegalHoldRecorder;
use FlexCrm\Modules\DocumentTemplates\Infrastructure\Persistence\Repositories\SignedRenderEntitlements;
use FlexCrm\Modules\DocumentVault\Tests\FilesTestScope;
use Illuminate\Contracts\Redis\Factory;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use PHPUnit\Framework\TestCase;

final class RenderIdempotencyTariffTest extends TestCase
{
    public function testCanonicalSnapshotAndFingerprintAreStableAcrossKeyOrder(): void
    {
        $first = TemplateFixtures::request(['snapshot' => (object) ['z' => '100.00', 'a' => [1, 2]]]);
        $same = TemplateFixtures::request(['snapshot' => (object) ['a' => [1, 2], 'z' => '100.00']]);
        $other = TemplateFixtures::request(['snapshot' => (object) ['a' => [2, 1], 'z' => '100.00']]);
        self::assertSame('{"a":[1,2],"z":"100.00"}', $first->snapshot);
        self::assertSame(hash('sha256', $first->snapshot), $first->snapshotSha256);
        self::assertSame($first->fingerprint, $same->fingerprint);
        self::assertNotSame($first->fingerprint, $other->fingerprint);
    }

    public function testDestinationAndHoldAreBoundToReplay(): void
    {
        $first = TemplateFixtures::request();
        self::assertNotSame($first->fingerprint, TemplateFixtures::request(['legal_hold_policy' => TemplateFixtures::policy()])->fingerprint);
        self::assertNotSame($first->fingerprint, TemplateFixtures::request(['target_folder_node_id' => FilesTestScope::ACTOR])->fingerprint);
    }

    public function testSnapshotHashMismatchIsRefused(): void
    {
        $this->expectExceptionMessage('invalid_render_snapshot');
        TemplateFixtures::request(['data_snapshot_sha256' => str_repeat('0', 64)]);
    }

    public function testHazardousAttendanceRequiresFiftyYears(): void
    {
        $this->expectExceptionMessage('invalid_legal_hold_policy');
        TemplateFixtures::request(['legal_hold_policy' => TemplateFixtures::policy(['basis_code' => 't13_hazardous_50y'])]);
    }

    public function testDisabledHoldNeedsNoStatutoryFieldsAndNeverWritesAHold(): void
    {
        $scope = FilesTestScope::forCompany();
        $request = TemplateFixtures::request(['legal_hold_policy' => (object) ['required' => false]]);
        $policy = $request->legalHoldPolicy;
        self::assertNotNull($policy);
        self::assertFalse($policy->required);
        self::assertNull($policy->basisCode);
        self::assertEquals($policy, LegalHoldPolicyDto::fromObject((object) $policy->fields()));

        $db = $this->createMock(Connection::class);
        $db->method('transactionLevel')->willReturn(1);
        $db->expects(self::never())->method('table');
        $source = new TemplateVersion($scope->scopeId, $scope->scopeId, 'contract', TemplateEngine::DeclarativeOoxml,
            $request->folder, $scope->scopeId, $request->snapshotSha256);
        $recorder = new PgRenderLegalHoldRecorder();
        foreach ([$policy, LegalHoldPolicyDto::fromObject(TemplateFixtures::policy(['required' => false]))] as $disabled) {
            $claim = new RenderClaim($scope->scopeId, $scope->scopeId, $source, $request->drive, $request->folder,
                $request->format, $request->snapshot, $disabled);
            self::assertNull($recorder->place($db, $scope, $claim, $scope->scopeId));
        }
    }

    public function testSignedSoloPolicyDeniesAnyPrincipal(): void
    {
        $this->assertTariffDecision(false, null, 'tariff_feature_disabled', 403);
    }

    public function testSignedAllowedPolicyReturnsExactStorageLimit(): void
    {
        $this->assertTariffDecision(true, '107374182400');
    }

    public function testKillSwitchWinsAgainstSignedAllowedPolicy(): void
    {
        $this->assertTariffDecision(true, null, 'tariff_feature_disabled', 403, featureKill: '1');
    }

    private function assertTariffDecision(
        bool $allowed,
        ?string $expected,
        ?string $problem = null,
        int $status = 200,
        ?string $featureKill = null,
    ): void {
        $jcs = new JcsCanonicalizer();
        $pair = sodium_crypto_sign_keypair();
        $account = FilesTestScope::COMPANY;
        $now = new DateTimeImmutable('-1 second');
        $claims = [
            'schema_version' => 1, 'signing_alg' => 'Ed25519', 'key_id' => 'fixture', 'account_id' => $account,
            'policy_epoch' => 14, 'issued_at' => $now->format(DATE_ATOM), 'expires_at' => $now->modify('+300 seconds')->format(DATE_ATOM),
            'features' => ['vaulter.doc_templates_pdf' => $allowed], 'limits' => ['storage.active_bytes' => '107374182400'],
        ];
        $canonical = $jcs->canonicalize(json_encode($claims, JSON_THROW_ON_ERROR));
        $claims['signature_ed25519'] = base64_encode(sodium_crypto_sign_detached(
            'flexcrm:entitlement_snapshot:v1:'.$canonical, sodium_crypto_sign_secretkey($pair),
        ));
        $body = $jcs->canonicalize(json_encode($claims, JSON_THROW_ON_ERROR));
        $redis = $this->createMock(Factory::class);
        $redis->expects(self::once())->method('connection')->with('central')->willReturn(new class ($body, $featureKill) {
            public function __construct(private string $body, private ?string $featureKill) {}

            public function mget(array $keys): array
            {
                TestCase::assertStringEndsWith(':vaulter.doc_templates_pdf', $keys[1]);

                return ['14', $this->featureKill, null, $this->body];
            }
        });
        $db = $this->createStub(DatabaseManager::class);
        $db->method('getConnections')->willReturn([]);
        $directory = sys_get_temp_dir().'/p56-keys-'.bin2hex(random_bytes(8));
        self::assertTrue(mkdir($directory, 0700));
        try {
            file_put_contents($directory.'/keys.json', json_encode(['keys' => ['fixture' => [
                'status' => 'active', 'public_key' => base64_encode(sodium_crypto_sign_publickey($pair)),
            ]]], JSON_THROW_ON_ERROR));
            $policy = new SignedRenderEntitlements($redis, $jcs, new ConnectionHygiene($db), new FileSecrets($directory));
            if ($problem === null) {
                self::assertSame($expected, $policy->storageLimit($account));
            } else {
                try {
                    $policy->storageLimit($account);
                    self::fail('The denied tariff was admitted.');
                } catch (RenderProblem $refusal) {
                    self::assertSame($problem, $refusal->problem);
                    self::assertSame($status, $refusal->status);
                }
            }
        } finally {
            unlink($directory.'/keys.json');
            rmdir($directory);
        }
    }
}
