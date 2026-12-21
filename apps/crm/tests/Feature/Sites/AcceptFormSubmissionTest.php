<?php

declare(strict_types=1);

namespace FlexCrm\Tests\CrmCore\Feature\Sites;

use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Sales\Application\Actions\ReceiveSiteRequestAction;
use FlexCrm\Modules\Sales\Application\Dtos\ReceiveSiteRequestInput;
use FlexCrm\Modules\Sales\Contracts\ReceiveSiteRequest;
use FlexCrm\Modules\Sales\Infrastructure\Repositories\ReceiveSiteRequestRepository;
use FlexCrm\Modules\Sites\Application\Actions\AcceptFormSubmissionAction;
use FlexCrm\Modules\Sites\Application\Actions\ActivateSiteReleaseAction;
use FlexCrm\Modules\Sites\Application\Actions\BindSiteDomainAction;
use FlexCrm\Modules\Sites\Application\Actions\PublishSiteAction;
use FlexCrm\Modules\Sites\Application\Actions\SaveSiteFormRevisionAction;
use FlexCrm\Modules\Sites\Application\Dtos\AcceptFormSubmissionInput;
use FlexCrm\Modules\Sites\Application\Dtos\PublishSiteInput;
use FlexCrm\Modules\Sites\Application\Queries\ReadPublicFormReceiptQuery;
use FlexCrm\Modules\Sites\Infrastructure\Queue\DeliverSiteSubmissionWorker;
use FlexCrm\Modules\Sites\Infrastructure\Queue\SiteReleaseWorker;
use FlexCrm\Modules\Sites\Infrastructure\Repositories\AcceptFormSubmissionRepository;
use FlexCrm\Modules\Sites\Infrastructure\Repositories\PublishSiteRepository;
use FlexCrm\Modules\Sites\Infrastructure\Repositories\SavePageRevisionRepository;
use FlexCrm\Modules\Sites\Presentation\Http\VerifiedPublicSiteHost;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\PostgresConnection;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class AcceptFormSubmissionTest extends TestCase
{
    private static ?PostgresConnection $db = null;
    private static string $rootDir = '';

    private string $accountId = '01950000-0000-7000-8000-000000000801';
    private string $companyId = '01950000-0000-7000-8000-000000000811';
    private string $otherCompanyId = '01950000-0000-7000-8000-000000000812';
    private string $actorId = '01950000-0000-7000-8000-000000000821';
    private string $domainClaimId = '01950000-0000-7000-8000-000000000831';

    public static function setUpBeforeClass(): void
    {
        if (is_file('/opt/flexcrm/apps/crm/vendor/autoload.php')) {
            require_once '/opt/flexcrm/apps/crm/vendor/autoload.php';
        }
        self::$rootDir = dirname(__DIR__, 5);
        spl_autoload_register(static function (string $class): void {
            foreach ([
                'FlexCrm\\Modules\\Sites\\' => self::$rootDir.'/modules/crm/Sites/src/',
                'FlexCrm\\Modules\\Sales\\' => self::$rootDir.'/modules/crm/Sales/src/',
            ] as $prefix => $baseDir) {
                if (str_starts_with($class, $prefix)) {
                    $file = $baseDir.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
                    if (is_file($file)) {
                        require_once $file;
                    }
                }
            }
        });

        $host = getenv('DB_HOST') ?: 'flexcrm-crmfunc-pg19';
        $port = getenv('DB_PORT') ?: '5432';
        $database = getenv('DB_DATABASE') ?: 'template_flexcrm_v1';
        $user = getenv('DB_USERNAME') ?: 'postgres';
        $password = getenv('DB_PASSWORD') ?: 'postgres';

        $pdo = new PDO(sprintf('pgsql:host=%s;port=%s;dbname=%s', $host, $port, $database), $user, $password, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);
        self::$db = new PostgresConnection($pdo, $database, '', ['driver' => 'pgsql']);

        $hasForms = self::$db->scalar("SELECT to_regclass('sites.form_versions')");
        if ($hasForms === null) {
            if (self::$db->scalar("SELECT to_regclass('sites.sites')") === null) {
                $m1 = require self::$rootDir.'/apps/crm/database/migrations/2026_12_18_001081_expand_sites.php';
                (new \ReflectionMethod($m1, 'upTenant'))->invoke($m1, self::$db, new RlsPolicyBuilder(self::$db, 'crm'));
            }
            if (self::$db->scalar("SELECT to_regclass('sites.releases')") === null) {
                $m2 = require self::$rootDir.'/apps/crm/database/migrations/2026_12_18_001082_expand_releases.php';
                (new \ReflectionMethod($m2, 'upTenant'))->invoke($m2, self::$db, new RlsPolicyBuilder(self::$db, 'crm'));
            }
            $m3 = require self::$rootDir.'/apps/crm/database/migrations/2026_12_18_001083_expand_forms.php';
            (new \ReflectionMethod($m3, 'upTenant'))->invoke($m3, self::$db, new RlsPolicyBuilder(self::$db, 'crm'));
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        self::assertNotNull(self::$db);
        self::$db->unprepared('RESET ROLE;');
        self::$db->unprepared("SELECT set_config('flexcrm.company_mode', 'system', false);");
        self::$db->unprepared('TRUNCATE sites.submissions, sites.form_versions, sites.release_pages, sites.releases, sites.page_versions, sites.pages, sites.sites CASCADE;');
        $this->setRuntimeScope($this->companyId);
    }

    protected function tearDown(): void
    {
        if (self::$db !== null) {
            self::$db->unprepared('RESET ROLE;');
        }
        parent::tearDown();
    }

    public function testFormRevisionPublishSubmitReplayRollbackAndWorkerDelivery(): void
    {
        $db = self::$db;
        self::assertNotNull($db);

        $siteId = '01950000-0000-7000-8000-000000000901';
        $hostname = 'forms.example.test';
        $this->insertSite($siteId, $hostname);

        // 1. Create page & save form revision (creates revision 2 and pins form version)
        $pageRepo = new SavePageRevisionRepository(static fn (): ConnectionInterface => $db);
        $page = $pageRepo->createPage($this->companyId, $this->actorId, $siteId, 1, 'Landing', [
            ['id' => 'hero-1', 'type' => 'hero', 'props' => ['heading' => 'Contact Us']],
        ], '01950000-0000-7000-8000-000000000910', $db);
        $pageId = $page['pageId'];

        $saveForm = new SaveSiteFormRevisionAction($db);
        $formRev1 = $saveForm->execute($this->companyId, $this->actorId, $siteId, $pageId, [
            'expectedVersion' => 1,
            'blockKey' => 'lead-form',
            'fields' => [
                ['key' => 'name', 'label' => 'Name', 'type' => 'text', 'required' => true, 'order' => 0],
                ['key' => 'email', 'label' => 'Email', 'type' => 'email', 'required' => true, 'order' => 1],
                ['key' => 'is_company', 'label' => 'Company?', 'type' => 'checkbox', 'required' => false, 'order' => 2],
                ['key' => 'company_name', 'label' => 'Company Name', 'type' => 'text', 'required' => true, 'order' => 3, 'visibleWhen' => ['field' => 'is_company', 'equals' => true]],
            ],
            'fieldMap' => [
                'name' => 'contact_name',
                'email' => 'contact_email',
                'company_name' => 'company_title',
            ],
            'consentPolicy' => [
                'processingRequired' => true,
                'processingVersion' => 'proc-v1',
                'marketingEnabled' => true,
                'marketingVersion' => 'mkt-v1',
            ],
            'duplicatePolicy' => 'merge',
            'assigneeQueueRef' => 'queue:sales-inbound',
            'schemaVersion' => 1,
        ], $db);

        self::assertSame(2, $formRev1['revisionNo']);
        self::assertSame(2, $formRev1['version']);

        // 2. Bind domain & publish Release 1 with revision 2
        $publishRepo = new PublishSiteRepository($db);
        $trustedDomains = [
            $hostname => [
                'tenantBinding' => 'acc_test_binding',
                'companyId' => $this->companyId,
                'siteId' => $siteId,
                'domainClaimId' => $this->domainClaimId,
            ],
        ];
        (new BindSiteDomainAction($publishRepo))->execute($this->companyId, $siteId, $hostname, 'dns-proof-1', 1, $trustedDomains, $db);

        $publishAction = new PublishSiteAction($publishRepo);
        $relWorker = new SiteReleaseWorker($publishRepo);
        $op1 = $publishAction->execute(
            $this->companyId,
            $this->actorId,
            PublishSiteInput::fromRaw($siteId, 2, [['path' => '/', 'pageId' => $pageId, 'revisionNo' => 2]], true),
            '01950000-0000-7000-8000-000000000921',
            $db,
        );
        $rel1 = $relWorker->handle([
            'companyId' => $this->companyId,
            'siteId' => $siteId,
            'releaseId' => $op1['releaseId'],
            'operationId' => $op1['operationId'],
            'expectedVersion' => 2,
        ], null, null, $db);
        $release1Id = $rel1['releaseId'];

        // 3. Submit form on Release 1 (conditional field hidden when is_company=false -> must pass!)
        $verifiedHost = new VerifiedPublicSiteHost($hostname, 'acc_test_binding', $this->companyId, $siteId, $this->domainClaimId);
        $subRepo = new AcceptFormSubmissionRepository($db);
        $submitAction = new AcceptFormSubmissionAction($subRepo);
        $receiptQuery = new ReadPublicFormReceiptQuery($subRepo);

        $input1 = new AcceptFormSubmissionInput(
            slug: 'lead-form',
            releaseId: $release1Id,
            formVersionId: $formRev1['formVersionId'],
            fields: ['name' => 'Alice', 'email' => 'alice@example.test', 'is_company' => false, 'company_name' => 'HiddenShouldBeIgnored'],
            consent: ['processingAccepted' => true, 'processingVersion' => 'proc-v1', 'marketingAccepted' => false],
            clientSubmissionId: 'client-sub-1',
            sessionToken: 'visitor-session-abc',
            pagePath: '/',
        );
        $accepted = $submitAction->execute($verifiedHost, $input1, $db);
        self::assertFalse($accepted['replayed']);
        self::assertSame('accepted', $accepted['status']);
        self::assertNotNull($accepted['intent']);
        self::assertArrayNotHasKey('company_title', $accepted['intent']['projectedFields']);
        self::assertSame('Alice', $accepted['intent']['projectedFields']['contact_name']);
        // Receipt must NOT leak CRM request ID
        self::assertStringNotContainsString($accepted['intent']['salesRequestId'], $accepted['receipt']);

        // 4. Double-click replay -> same receipt, 1 DB row
        $replayed = $submitAction->execute($verifiedHost, $input1, $db);
        self::assertTrue($replayed['replayed']);
        self::assertSame($accepted['receipt'], $replayed['receipt']);
        self::assertSame(1, (int) $db->scalar('SELECT count(*) FROM sites.submissions WHERE company_id = ?::uuid', [$this->companyId]));

        // 5. Same key with different payload -> 409 conflict
        $conflictInput = new AcceptFormSubmissionInput(
            slug: 'lead-form',
            releaseId: $release1Id,
            formVersionId: $formRev1['formVersionId'],
            fields: ['name' => 'Bob', 'email' => 'bob@example.test', 'is_company' => false],
            consent: ['processingAccepted' => true, 'processingVersion' => 'proc-v1'],
            clientSubmissionId: 'client-sub-1',
            sessionToken: 'visitor-session-abc',
            pagePath: '/',
        );
        try {
            $submitAction->execute($verifiedHost, $conflictInput, $db);
            self::fail('Expected 409 submission_payload_conflict.');
        } catch (DomainProblem $e) {
            self::assertSame(409, $e->httpStatus());
            self::assertSame('sites.submission_payload_conflict', $e->errorCode);
        }

        // 6. Employee-only field injection -> 422 forbidden_field
        $spoofInput = new AcceptFormSubmissionInput(
            slug: 'lead-form',
            releaseId: $release1Id,
            formVersionId: $formRev1['formVersionId'],
            fields: ['name' => 'Mallory', 'email' => 'm@example.test', 'company_id' => $this->otherCompanyId],
            consent: ['processingAccepted' => true],
            clientSubmissionId: 'client-sub-spoof',
            sessionToken: 'visitor-session-abc',
        );
        try {
            $submitAction->execute($verifiedHost, $spoofInput, $db);
            self::fail('Expected 422 forbidden_field.');
        } catch (DomainProblem $e) {
            self::assertSame(422, $e->httpStatus());
            self::assertSame('sites.forbidden_field', $e->errorCode);
        }

        // 7. Missing processing consent -> 422 consent_required
        $noConsent = new AcceptFormSubmissionInput(
            slug: 'lead-form',
            releaseId: $release1Id,
            formVersionId: $formRev1['formVersionId'],
            fields: ['name' => 'NoConsent', 'email' => 'nc@example.test'],
            consent: ['processingAccepted' => false],
            clientSubmissionId: 'client-sub-noconsent',
            sessionToken: 'visitor-session-abc',
        );
        try {
            $submitAction->execute($verifiedHost, $noConsent, $db);
            self::fail('Expected 422 consent_required.');
        } catch (DomainProblem $e) {
            self::assertSame(422, $e->httpStatus());
            self::assertSame('sites.consent_required', $e->errorCode);
        }

        // 8. Receipt check: valid session -> accepted; wrong session -> 404
        $status1 = $receiptQuery->execute($verifiedHost, $accepted['receipt'], 'visitor-session-abc', $db);
        self::assertSame('accepted', $status1['status']);
        try {
            $receiptQuery->execute($verifiedHost, $accepted['receipt'], 'other-visitor-session', $db);
            self::fail('Expected 404 for wrong visitor session.');
        } catch (DomainProblem $e) {
            self::assertSame(404, $e->httpStatus());
        }

        // 9. Publish Release 2 -> new key on old Release 1 gets 409; replay of already-accepted submission on Release 1 STILL returns same receipt!
        $formRev2 = $saveForm->execute($this->companyId, $this->actorId, $siteId, $pageId, [
            'expectedVersion' => 2,
            'blockKey' => 'lead-form',
            'fields' => [
                ['key' => 'name', 'label' => 'Full Name', 'type' => 'text', 'required' => true, 'order' => 0],
            ],
            'fieldMap' => ['name' => 'contact_name'],
            'consentPolicy' => ['processingRequired' => true, 'processingVersion' => 'proc-v2'],
            'duplicatePolicy' => 'create_new',
        ], $db);
        $op2 = $publishAction->execute(
            $this->companyId,
            $this->actorId,
            PublishSiteInput::fromRaw($siteId, 3, [['path' => '/', 'pageId' => $pageId, 'revisionNo' => $formRev2['revisionNo']]], true),
            '01950000-0000-7000-8000-000000000922',
            $db,
        );
        $relWorker->handle([
            'companyId' => $this->companyId,
            'siteId' => $siteId,
            'releaseId' => $op2['releaseId'],
            'operationId' => $op2['operationId'],
            'expectedVersion' => 3,
        ], null, null, $db);

        // New key on old Release 1 -> 409 release_outdated
        $staleNew = new AcceptFormSubmissionInput(
            slug: 'lead-form',
            releaseId: $release1Id,
            formVersionId: $formRev1['formVersionId'],
            fields: ['name' => 'Stale', 'email' => 'stale@example.test'],
            consent: ['processingAccepted' => true],
            clientSubmissionId: 'client-sub-new-on-old-release',
            sessionToken: 'visitor-session-abc',
        );
        try {
            $submitAction->execute($verifiedHost, $staleNew, $db);
            self::fail('Expected 409 release_outdated.');
        } catch (DomainProblem $e) {
            self::assertSame(409, $e->httpStatus());
            self::assertSame('sites.release_outdated', $e->errorCode);
        }

        // Replay of already-accepted submission on old Release 1 -> still returns same receipt!
        $replayedAfterSwitch = $submitAction->execute($verifiedHost, $input1, $db);
        self::assertTrue($replayedAfterSwitch['replayed']);
        self::assertSame($accepted['receipt'], $replayedAfterSwitch['receipt']);

        // 10. Worker delivery: transient error -> uncertain, then retry -> linked & receipt shows processed
        $failingPort = new class implements ReceiveSiteRequest {
            public function receive(ReceiveSiteRequestInput $input, ?ConnectionInterface $db = null): array
            {
                throw new RuntimeException('Simulated transient Sales timeout');
            }
        };
        $failingWorker = new DeliverSiteSubmissionWorker($failingPort, $subRepo);
        $uncertainRes = $failingWorker->handle($accepted['intent'], $db);
        self::assertSame('uncertain', $uncertainRes['state']);
        self::assertSame('uncertain', $receiptQuery->execute($verifiedHost, $accepted['receipt'], 'visitor-session-abc', $db)['status']);

        $okPort = new class implements ReceiveSiteRequest {
            public function receive(ReceiveSiteRequestInput $input, ?ConnectionInterface $db = null): array
            {
                return [
                    'requestId' => $input->requestId,
                    'pipelineId' => '01950000-0000-7000-8000-000000000701',
                    'stageId' => '01950000-0000-7000-8000-000000000702',
                    'status' => 'new',
                    'sourceRef' => $input->sourceRef,
                    'replayed' => false,
                    'duplicateAction' => $input->duplicatePolicy,
                ];
            }
        };
        $okWorker = new DeliverSiteSubmissionWorker($okPort, $subRepo);
        $linkedRes = $okWorker->handle($accepted['intent'], $db);
        self::assertSame('linked', $linkedRes['state']);
        self::assertSame($accepted['intent']['salesRequestId'], $linkedRes['requestId']);
        self::assertSame('processed', $receiptQuery->execute($verifiedHost, $accepted['receipt'], 'visitor-session-abc', $db)['status']);

        // 11. RLS isolation: other company sees 0 form_versions and 0 submissions
        $this->setRuntimeScope($this->otherCompanyId);
        self::assertSame(0, (int) $db->scalar('SELECT count(*) FROM sites.form_versions'));
        self::assertSame(0, (int) $db->scalar('SELECT count(*) FROM sites.submissions'));
    }

    private function insertSite(string $siteId, string $hostname): void
    {
        self::assertNotNull(self::$db);
        self::$db->insert(
            'INSERT INTO sites.sites (company_id, id, hostname, owner_id) VALUES (?::uuid, ?::uuid, ?, ?::uuid)',
            [$this->companyId, $siteId, $hostname, $this->actorId],
        );
    }

    private function setRuntimeScope(string $companyId): void
    {
        self::assertNotNull(self::$db);
        self::$db->unprepared('RESET ROLE;');
        self::$db->unprepared("SELECT set_config('flexcrm.account_id', '{$this->accountId}', false);");
        self::$db->unprepared("SELECT set_config('flexcrm.company_id', '{$companyId}', false);");
        self::$db->unprepared("SELECT set_config('flexcrm.active_company_id', '{$companyId}', false);");
        self::$db->unprepared("SELECT set_config('flexcrm.visible_company_ids', '{{$companyId}}', false);");
        self::$db->unprepared("SELECT set_config('flexcrm.company_mode', 'company', false);");
        self::$db->unprepared('SET ROLE crm_core_runtime;');
    }
}
