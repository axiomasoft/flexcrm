<?php

declare(strict_types=1);

namespace FlexCrm\Tests\Crm\E2E;

use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Runtime\Http\ContextRequestBoundaryMiddleware;
use FlexCrm\Modules\Sales\Application\Consent\Services\MarketingConsentService;
use FlexCrm\Modules\Sales\Application\Consent\SuppressionReason;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Sales\Infrastructure\Consent\EncryptedUnsubscribeTokens;
use FlexCrm\Modules\Sales\Presentation\Http\Controllers\UnsubscribeAdmission;
use FlexCrm\Tests\CrmCore\Feature\OrgStructure\OrgHttpPostgresTestCase;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Response;
use Tenant\Laravel\Http\ContextRequestBoundary;

require_once dirname(__DIR__).'/Feature/OrgStructure/OrgRestApiTest.php';

#[Group('pg-integration')]
#[Group('Phase04E2E')]
final class MarketingConsentAndRfc8058Test extends OrgHttpPostgresTestCase
{
    private string $recipient;
    private string $list;

    protected function setUp(): void
    {
        parent::setUp();
        $this->recipient = UuidV7::generate();
        $this->list = UuidV7::generate();
    }

    public function testDeliveryRequiresActiveConsentAndIsStagedOnlyOnce(): void
    {
        $delivery = UuidV7::generate();
        $consent = $this->app->make(MarketingConsentService::class);
        $this->tenant(function () use ($consent, $delivery): void {
            try {
                $consent->stageDelivery($this->recipient, $this->list, $delivery);
                self::fail('Delivery must require active consent.');
            } catch (DomainProblem $problem) {
                self::assertSame(['sales.marketing_consent_required', 403], [$problem->errorCode, $problem->httpStatus()]);
            }
        });
        self::assertSame(0, $this->admin->table('crm.marketing_delivery_intents')->count());

        $this->tenant(function () use ($consent, $delivery): void {
            $consent->resubscribe($this->recipient, $this->list);
            $consent->stageDelivery($this->recipient, $this->list, $delivery);
            $consent->stageDelivery($this->recipient, $this->list, $delivery);
        });
        self::assertSame(1, $this->admin->table('crm.marketing_delivery_intents')->where('delivery_id', $delivery)->count());

        $foreign = $this->tenant(function (): array {
            $db = $this->app->make(ScopedDatabasePort::class);

            return $db->run(fn (): array => [
                $db->connection()->table('crm.marketing_consents')->where('recipient_id', $this->recipient)->count(),
                $db->connection()->table('crm.marketing_delivery_intents')->where('recipient_id', $this->recipient)->count(),
            ]);
        }, $this->foreignUser, $this->foreignCompany);
        self::assertSame([0, 0], $foreign);
    }

    public function testDatabaseFailureRollsSuppressionRevocationAndDeliveryCancellationBackTogether(): void
    {
        $delivery = UuidV7::generate();
        $consent = $this->app->make(MarketingConsentService::class);
        $this->tenant(function () use ($consent, $delivery): void {
            $consent->resubscribe($this->recipient, $this->list);
            $consent->stageDelivery($this->recipient, $this->list, $delivery);
        });
        $this->admin->unprepared(<<<'SQL'
            CREATE FUNCTION crm.phase04_fail_revocation() RETURNS trigger
            LANGUAGE plpgsql SET search_path = pg_catalog, pg_temp AS $$
            BEGIN
                RAISE EXCEPTION 'injected revocation failure';
            END;
            $$;
            CREATE TRIGGER phase04_fail_revocation BEFORE UPDATE OF revoked_at
                ON crm.marketing_consents FOR EACH ROW EXECUTE FUNCTION crm.phase04_fail_revocation();
            SQL);
        try {
            $this->tenant(fn () => $consent->suppressAndRevoke($this->recipient, $this->list, SuppressionReason::Complaint));
            self::fail('The database must reject the revocation.');
        } catch (QueryException $error) {
            self::assertSame('P0001', $error->errorInfo[0]);
        } finally {
            $this->admin->unprepared('DROP TRIGGER phase04_fail_revocation ON crm.marketing_consents; DROP FUNCTION crm.phase04_fail_revocation()');
        }

        self::assertSame(0, $this->admin->table('crm.marketing_suppressions')->count());
        self::assertNull($this->admin->table('crm.marketing_consents')->sole()->revoked_at);
        self::assertNull($this->admin->table('crm.marketing_delivery_intents')->sole()->cancelled_at);
    }

    public function testHardBounceAndComplaintSurviveAnUnsubscribeAndBlockAutomaticLift(): void
    {
        $consent = $this->app->make(MarketingConsentService::class);
        foreach ([SuppressionReason::HardBounce, SuppressionReason::Complaint] as $reason) {
            $list = UuidV7::generate();
            $this->tenant(function () use ($consent, $reason, $list): void {
                $consent->resubscribe($this->recipient, $list);
                $consent->suppressAndRevoke($this->recipient, $list, $reason);
                $consent->suppressAndRevoke($this->recipient, $list, SuppressionReason::Unsubscribe);
                try {
                    $consent->resubscribe($this->recipient, $list);
                    self::fail('Automatic resubscription must require a manual lift.');
                } catch (DomainProblem $problem) {
                    self::assertSame(['sales.suppression_manual_lift_required', 409], [$problem->errorCode, $problem->httpStatus()]);
                }
            });
            $row = $this->admin->table('crm.marketing_suppressions')->where('list_id', $list)->sole();
            self::assertSame([$reason->value, 'manual_only'], [$row->reason, $row->lift_mode]);
        }
    }

    public function testActualUnsubscribeRouteRejectsGetAndCorrectPostRevokesConsent(): void
    {
        $consent = $this->app->make(MarketingConsentService::class);
        $tokens = $this->app->make(EncryptedUnsubscribeTokens::class);
        $token = $this->tenant(function () use ($consent, $tokens): string {
            $consent->resubscribe($this->recipient, $this->list);

            return $tokens->issue($this->recipient, $this->list);
        });
        $path = EncryptedUnsubscribeTokens::PATH.$token;
        $get = $this->unsubscribeRequest('GET', $path);
        self::assertSame(405, $get->getStatusCode());
        self::assertSame('POST', $get->headers->get('Allow'));
        self::assertNull($this->admin->table('crm.marketing_consents')->sole()->revoked_at);

        $tampered = ($token[0] === 'A' ? 'B' : 'A').substr($token, 1);
        self::assertSame(403, $this->unsubscribeRequest('POST', EncryptedUnsubscribeTokens::PATH.$tampered)->getStatusCode());
        self::assertSame(422, $this->unsubscribeRequest('POST', $path)->getStatusCode());
        self::assertNull($this->admin->table('crm.marketing_consents')->sole()->revoked_at);

        $post = $this->unsubscribeRequest('POST', $path, ['List-Unsubscribe' => 'One-Click']);
        self::assertSame(200, $post->getStatusCode(), (string) $post->getContent());
        self::assertNotNull($this->admin->table('crm.marketing_consents')->sole()->revoked_at);
        self::assertSame('unsubscribe', $this->admin->table('crm.marketing_suppressions')->sole()->reason);
    }

    private function unsubscribeRequest(string $method, string $path, array $fields = []): Response
    {
        $request = Request::create($path, $method, $fields, server: ['CONTENT_TYPE' => 'application/x-www-form-urlencoded']);
        $kernel = $this->app->make(Kernel::class);
        $middleware = $kernel->getGlobalMiddleware();
        // Exercise the real admission and route through handle, without the front controller's deferred send().
        $kernel->setGlobalMiddleware(array_values(array_diff($middleware, [
            ContextRequestBoundaryMiddleware::class, UnsubscribeAdmission::class,
        ])));
        try {
            $boundary = $this->app->make(ContextRequestBoundary::class);

            return $this->app->make(UnsubscribeAdmission::class)->handle($request, fn (Request $request): Response =>
                $boundary->handle($request, $kernel));
        } finally {
            $kernel->setGlobalMiddleware($middleware);
        }
    }
}
