<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Tests\Integration;

use Closure;
use FlexCrm\Modules\Messenger\Application\Ports\AttachmentRepository;
use FlexCrm\Modules\Messenger\Application\Ports\ChannelRepository;
use FlexCrm\Modules\Messenger\Application\Ports\ContentAddressedStorage;
use FlexCrm\Modules\Messenger\Application\Ports\MalwareScanner;
use FlexCrm\Modules\Messenger\Application\Ports\MessengerTransaction;
use FlexCrm\Modules\Messenger\Application\Ports\UploadSessions;
use FlexCrm\Modules\Messenger\Application\Ports\VaulterMediaAuthority;
use FlexCrm\Modules\Messenger\Application\Ports\VoiceWaveforms;
use FlexCrm\Modules\Messenger\Application\Services\ChannelPolicy;
use FlexCrm\Modules\Messenger\Application\Services\MessengerAttachments;
use FlexCrm\Modules\Messenger\Domain\AttachmentUpload;
use FlexCrm\Modules\Messenger\Domain\MessengerProblem;
use FlexCrm\Modules\Messenger\Domain\VaulterPointer;
use FlexCrm\Modules\Messenger\Domain\VaulterUploadSession;
use FlexCrm\Modules\Messenger\Infrastructure\Media\ClamAvScanner;
use FlexCrm\Modules\Messenger\Tests\Support\AccessFixture as Fixture;
use FlexCrm\Modules\Messenger\Tests\Support\CommsApplication;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__).'/Support/AccessFixture.php';
require_once dirname(__DIR__).'/Support/CommsApplication.php';

final class AttachmentSecurityTest extends TestCase
{
    #[DataProvider('scannerFailures')]
    public function testScanFailuresNeverPublishThePointer(string $scannerResponse, int $status, string $code): void
    {
        $upload = new AttachmentUpload(Fixture::ATTACHMENT, Fixture::CHANNEL, Fixture::MESSAGE, __FILE__, false);
        $pointer = VaulterPointer::parse('vaulter:'.Fixture::ATTACHMENT.':'.Fixture::MESSAGE.':'.hash_file('sha256', __FILE__));
        $lease = 'current-lease';
        $scopeOpen = false;
        $transactions = $this->createStub(MessengerTransaction::class);
        $transactions->method('run')->willReturnCallback(static function ($scope, Closure $work) use (&$scopeOpen): mixed {
            self::assertFalse($scopeOpen);
            $scopeOpen = true;
            try {
                return $work();
            } finally {
                $scopeOpen = false;
            }
        });
        $channels = $this->createStub(ChannelRepository::class);
        $channels->method('forMember')->willReturn(['company_id' => Fixture::COMPANY_A, 'visibility_scope' => 'company_private', 'is_frozen' => false]);
        $attachments = $this->createMock(AttachmentRepository::class);
        $attachments->expects($this->once())->method('claim')->willReturn(['state' => 'submitting', 'lease' => $lease, 'pointer' => null]);
        $attachments->expects($status === 422 ? $this->once() : $this->never())->method('finish')
            ->with(Fixture::ATTACHMENT, $lease, $pointer, '1.5.5/123', false);
        $attachments->expects($status === 503 ? $this->once() : $this->never())->method('markUncertain')->with(Fixture::ATTACHMENT, $lease);
        $sessions = $this->createStub(UploadSessions::class);
        $sessions->method('create')->willReturnCallback(static function () use (&$scopeOpen, $pointer): VaulterUploadSession {
            self::assertFalse($scopeOpen);

            return new VaulterUploadSession($pointer, 'https://storage.invalid', null);
        });
        $storage = $this->createStub(ContentAddressedStorage::class);
        $storage->method('put')->willReturnCallback(static function () use (&$scopeOpen): bool {
            self::assertFalse($scopeOpen);

            return true;
        });
        $scanner = $this->createStub(MalwareScanner::class);
        $scanner->method('scan')->willReturnCallback(static function () use (&$scopeOpen, $scannerResponse): array {
            self::assertFalse($scopeOpen);

            return ['clean' => ClamAvScanner::classify($scannerResponse), 'definitions' => '1.5.5/123'];
        });
        $custody = $this->createMock(VaulterMediaAuthority::class);
        $custody->expects($this->never())->method('acceptClean');
        $custody->expects($status === 422 ? $this->once() : $this->never())->method('quarantine')
            ->willReturnCallback(static function () use (&$scopeOpen): void {
                self::assertFalse($scopeOpen);
            });
        $waveforms = $this->createMock(VoiceWaveforms::class);
        $waveforms->expects($this->never())->method('enqueue');
        $service = new MessengerAttachments($transactions, new ChannelPolicy($channels), $attachments, $sessions, $storage, $scanner, $custody, $waveforms);

        try {
            $service->upload(Fixture::access(), $upload);
            self::fail('An unclean attachment was published.');
        } catch (MessengerProblem $problem) {
            self::assertSame($status, $problem->status);
            self::assertSame($code, $problem->problemCode);
        }
    }

    public static function scannerFailures(): iterable
    {
        yield 'EICAR signature' => ['stream: Eicar-Signature FOUND', 422, 'attachment_quarantined'];
        yield 'ECANCELED' => ['stream: ECANCELED ERROR', 503, 'malware_scan_unavailable'];
        yield 'scanner timeout' => ["COMMAND READ TIMED OUT\n", 503, 'malware_scan_unavailable'];
        yield 'empty response' => ['', 503, 'malware_scan_unavailable'];
    }

    public function testUnauthorizedDownloadDisclosesNoAccelerationHeader(): void
    {
        $app = CommsApplication::boot();
        $response = $app->make(Kernel::class)->handle(Request::create('/api/v1/comms/attachments/'.Fixture::ATTACHMENT));
        self::assertSame(403, $response->getStatusCode());
        self::assertFalse($response->headers->has('X-Accel-Redirect'));
        self::assertSame('application/problem+json', $response->headers->get('Content-Type'));
    }

    public function testAnAdmittedNonMemberCannotObtainAnAccelerationHeader(): void
    {
        $app = CommsApplication::boot();
        $transactions = $this->createStub(MessengerTransaction::class);
        $transactions->method('run')->willReturnCallback(static fn ($scope, Closure $work) => $work());
        $app->instance(MessengerTransaction::class, $transactions);
        $attachments = $this->createStub(AttachmentRepository::class);
        $attachments->method('cleanAttachment')->willReturn(null);
        $app->instance(AttachmentRepository::class, $attachments);
        $custody = $this->createMock(VaulterMediaAuthority::class);
        $custody->expects($this->never())->method('authorizeDownload');
        $app->instance(VaulterMediaAuthority::class, $custody);

        $request = Request::create('/api/v1/comms/attachments/'.Fixture::ATTACHMENT);
        $request->attributes->set(\FlexCrm\Modules\Messenger\Domain\MessengerAccess::class, Fixture::access());
        $response = $app->make(Kernel::class)->handle($request);
        self::assertSame(403, $response->getStatusCode());
        self::assertFalse($response->headers->has('X-Accel-Redirect'));
        self::assertStringContainsString('attachment_access_denied', $response->getContent());
    }
}
