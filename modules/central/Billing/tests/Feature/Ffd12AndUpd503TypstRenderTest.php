<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Billing\Tests\Feature;

use DateTimeImmutable;
use Flex\Kernel\Problem\DomainProblem;
use Flex\Wire\Client\WireClient;
use Flex\Wire\Server\WireCall;
use Flex\Wire\Signing\{KeyRingInterface, WireContext, WireHeaderConfig, WireKey};
use Flex\Wire\Testing\{ContractDouble, DoubleServer};
use Flex\Wire\{WireOperation, WireProtocol, WireResult};
use FlexCrm\Modules\Billing\Contracts\BillingScopeContext;
use FlexCrm\Modules\Billing\Domain\BillingScope;
use FlexCrm\Modules\Billing\Domain\Fiscal\Ffd12ReceiptKind;
use FlexCrm\Modules\Billing\Domain\Tax\{Ffd12VatTagMapper, RuVatCalculator};
use FlexCrm\Modules\Billing\Infrastructure\Documents\TypstClosingDocumentRenderer;
use FlexCrm\Modules\Billing\Infrastructure\Documents\VaulterBillingDocumentStoreAdapter;
use FlexCrm\Modules\Billing\Infrastructure\Fiscal\Ffd12ReceiptPayloadBuilder;
use Illuminate\Container\Container;
use Illuminate\Database\Connectors\ConnectionFactory;
use Illuminate\Database\DatabaseManager;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Symfony\Component\Process\Process;

final class Ffd12AndUpd503TypstRenderTest extends TestCase
{
    public function test_ffd12_payment_closing_refund_and_exemption_vectors(): void
    {
        $builder = new Ffd12ReceiptPayloadBuilder(new Ffd12VatTagMapper(), new RuVatCalculator());
        $now = new DateTimeImmutable('2026-06-01T12:00:00Z');
        $line = ['name' => 'Лицензия', 'subject' => 'intellectual_property', 'grossMinor' => 122_00,
            'taxPoint' => '2026-06-01', 'vatBps' => 2200];
        $payment = ['buyerKind' => 'b2b', 'paymentMethod' => 'card', 'stage' => 'payment',
            'paymentKind' => 'prepayment', 'lines' => [$line]];
        $receipt = $builder->build($payment, Ffd12ReceiptKind::Sale, 122_00, $now, true);
        self::assertSame(4, $receipt[1209]);
        self::assertSame(1, $receipt[1054]);
        self::assertSame([1, 10, 12], [$receipt[1059][0][1214], $receipt[1059][0][1212], $receipt[1059][0][1199]]);
        self::assertArrayNotHasKey(1234, $receipt);
        $advance = $builder->build(array_replace($payment, ['paymentKind' => 'advance']), Ffd12ReceiptKind::Sale, 122_00, $now, true);
        self::assertSame(3, $advance[1059][0][1214]);
        self::assertNull($builder->build(array_replace($payment, ['paymentMethod' => 'bank_wire']), Ffd12ReceiptKind::Sale, 122_00, $now, true));
        self::assertNull($builder->build(array_replace($payment, ['paymentMethod' => 'sbp']), Ffd12ReceiptKind::Sale, 122_00, $now, false));
        self::assertSame(4, $builder->build(array_replace($payment, ['paymentMethod' => 'sbp']), Ffd12ReceiptKind::Sale, 122_00, $now, true)[1209]);

        $closing = array_replace($payment, ['buyerKind' => 'b2c', 'stage' => 'closing',
            'advanceOffsetMinor' => 100_00, 'monthlyAggregate' => true]);
        $receipt = $builder->build($closing, Ffd12ReceiptKind::Sale, 122_00, $now, true);
        self::assertSame([4, 9, 11], [$receipt[1059][0][1214], $receipt[1059][0][1212], $receipt[1059][0][1199]]);
        self::assertSame('10000', $receipt[1215]);
        self::assertSame('2200', $receipt[1081]);

        $cutover = new DateTimeImmutable('2027-02-28T21:00:00.000000Z');
        $cashless = ['cashlessPayments' => [['amountMinor' => 2200, 'methodCode' => 1, 'id' => 'provider-payment']]];
        $receipt = $builder->build($closing + $cashless, Ffd12ReceiptKind::Sale, 122_00, $cutover, true);
        self::assertSame([[1235 => [1082 => '2200', 1236 => 1, 1237 => 'provider-payment']]], $receipt[1234]);

        $refund = ['buyerKind' => 'b2c', 'paymentMethod' => 'card', 'stage' => 'refund', 'lines' => []];
        foreach ([2000, 500, 700, 0] as $index => $bps) {
            $refund['lines'][] = ['name' => 'Услуга', 'subject' => 'service', 'grossMinor' => 100,
                'originalFiscalLine' => ['ref' => 'original-'.$index, 'taxPoint' => '2025-12-31', 'vatBps' => $bps, 'grossMinor' => 200, 'vatMinor' => [33, 10, 13, 0][$index]]];
        }
        $receipt = $builder->build($refund, Ffd12ReceiptKind::Refund, 400, $now, true);
        self::assertSame(2, $receipt[1054]);
        self::assertSame([1, 7, 8, 6], array_column($receipt[1059], 1199));
        self::assertSame(['17', '5', '7', '0'], array_column($receipt[1059], 1200));
        self::assertSame(['original-0', 'original-1', 'original-2', 'original-3'], array_column($receipt[1059], 'originalFiscalLineRef'));

        $this->expectException(InvalidArgumentException::class);
        $builder->build(array_replace($closing, ['buyerKind' => 'b2b']), Ffd12ReceiptKind::Sale, 122_00, $now, true);
    }

    public function test_vaulter_binding_rejects_cross_seller_and_environment_before_wire(): void
    {
        $keys = $this->createStub(KeyRingInterface::class);
        $key = new WireKey('test', str_repeat('k', 32));
        $keys->method('signingKey')->willReturn($key);
        $keys->method('verificationKey')->willReturn($key);
        $header = new WireHeaderConfig('FlexCrm', 'central', ['central', 'crm', 'files', 'messenger', 'feed', 'ai'], 'central', signatureSuffix: 'Context-Sig');
        $pdf = '%PDF-test-fixture';
        $digest = 'sha256:'.hash('sha256', $pdf);
        $server = new DoubleServer(new WireProtocol(new WireHeaderConfig('FlexCrm', 'files', ['central', 'crm', 'files', 'messenger', 'feed', 'ai'], 'central', signatureSuffix: 'Context-Sig'), $keys),
            new WireOperation('files.billing.store', 'POST', '/internal/v1/files/billing/store'),
            static function (WireCall $call) use ($pdf, $digest): WireResult {
                $input = $call->payload();
                self::assertSame('seller-a', $input->seller_ref);
                self::assertSame('test', $input->environment);
                self::assertSame('render:a', $input->upload_key);
                self::assertSame($digest, $input->output_digest);
                self::assertSame($pdf, base64_decode($input->bytes_base64, true));

                return WireResult::applied((object) ['seller_ref' => $input->seller_ref, 'environment' => $input->environment,
                    'upload_key' => $input->upload_key, 'vaulter_ref' => 'vaulter:a:b:c', 'output_digest' => $digest,
                    'content_type' => 'application/pdf', 'byte_size' => strlen($pdf)]);
            });
        $transport = new ContractDouble($server);
        $wire = new WireClient(new WireProtocol($header, $keys), $transport, static fn (): array => []);
        $scopes = $this->createStub(BillingScopeContext::class);
        $scopes->method('current')->willReturn(new BillingScope('tenant', 'installation', 'seller-a', 'test', 'actor'));
        $container = new Container();
        $db = new DatabaseManager($container, new ConnectionFactory($container));
        $archive = new VaulterBillingDocumentStoreAdapter($db, $scopes, $this->createStub(ClockInterface::class), $wire,
            static fn (): WireContext => self::wireContext($header));
        $blob = $archive->store([
            'sellerRef' => 'seller-a',
            'environment' => 'test',
            'uploadKey' => 'render:a',
            'contentType' => 'application/pdf',
            'bytes' => $pdf,
            'outputDigest' => $digest,
        ]);
        self::assertSame($digest, $blob['outputDigest']);
        foreach ([['seller-b', 'test'], ['seller-a', 'live']] as [$seller, $environment]) {
            try {
                $archive->issueReadGrant([
                    'sellerRef' => $seller,
                    'environment' => $environment,
                    'blobRef' => $blob['blobRef'],
                    'actorRef' => 'actor',
                    'ttlSeconds' => 30,
                ]);
                self::fail('Cross-scope blob reference reached Vaulter.');
            } catch (DomainProblem) {
                self::assertCount(1, $transport->calls);
            }
        }
    }

    public function test_renderer_uses_signed_frozen_snapshot_and_checks_pdf_identity(): void
    {
        $keys = $this->createStub(KeyRingInterface::class);
        $key = new WireKey('test', str_repeat('k', 32));
        $keys->method('signingKey')->willReturn($key);
        $keys->method('verificationKey')->willReturn($key);
        $header = new WireHeaderConfig('FlexCrm', 'central', ['central', 'crm', 'files', 'messenger', 'feed', 'ai'], 'central', signatureSuffix: 'Context-Sig');
        $pdf = '%PDF-render-fixture';
        $digest = 'sha256:'.hash('sha256', $pdf);
        $server = new DoubleServer(new WireProtocol(new WireHeaderConfig('FlexCrm', 'files', ['central', 'crm', 'files', 'messenger', 'feed', 'ai'], 'central', signatureSuffix: 'Context-Sig'), $keys),
            new WireOperation('files.billing.render', 'POST', '/internal/v1/files/billing/render'),
            static function (WireCall $call) use ($pdf, $digest): WireResult {
                $input = $call->payload();
                self::assertSame('invoice_v1', $input->template_code);
                self::assertSame('pdf_a2b', $input->format);
                self::assertSame('2026-04-01', $input->snapshot->date);
                self::assertSame('122.00', $input->snapshot->total);

                return WireResult::applied((object) [
                    'seller_ref' => $input->seller_ref, 'environment' => $input->environment, 'upload_key' => $input->upload_key,
                    'template_digest' => $input->template_digest, 'approved_snapshot_digest' => $input->approved_snapshot_digest,
                    'output_digest' => $digest, 'content_type' => 'application/pdf', 'bytes_base64' => base64_encode($pdf),
                ]);
            });
        $transport = new ContractDouble($server);
        $wire = new WireClient(new WireProtocol($header, $keys), $transport, static fn (): array => []);
        $scopes = $this->createStub(BillingScopeContext::class);
        $scopes->method('current')->willReturn(new BillingScope('tenant', 'installation', 'seller-a', 'test', 'actor'));
        $container = new Container();
        $db = new DatabaseManager($container, new ConnectionFactory($container));
        $files = new VaulterBillingDocumentStoreAdapter($db, $scopes, $this->createStub(ClockInterface::class), $wire,
            static fn (): WireContext => self::wireContext($header));
        $render = new TypstClosingDocumentRenderer($files);
        $input = [
            'sellerRef' => 'seller-a',
            'environment' => 'test',
            'legalDocumentRef' => 'legal-ref-1',
            'documentRevision' => 1,
            'legalNumber' => 'П83-1',
            'documentType' => 'invoice',
            'approvedSnapshotDigest' => 'approved-digest',
            'templateId' => 'invoice_v1',
            'templateVersion' => '1',
            'templateDigest' => 'template-digest',
            'locale' => 'ru-RU',
            'currency' => 'RUB',
            'subtotalMinor' => 10_000,
            'taxMinor' => 2_200,
            'totalMinor' => 12_200,
            'sellerSnapshot' => ['name' => 'Поставщик', 'inn' => '123456789012', 'ogrn_or_ogrnip' => '123456789012345', 'ogrnip_issued_date' => '2020-03-15'],
            'buyerSnapshot' => ['name' => 'Покупатель'],
            'taxSnapshot' => ['taxPoint' => '2026-03-31'],
            'termsSnapshot' => ['advanceInvoiceRefs' => ['АВ-42 от 2026-01-12'], 'advanceOffsetMinor' => 10_000],
            'linesSnapshot' => [[
                'description' => 'Лицензия', 'taxRate' => '0.22', 'quantity' => '1', 'unitPriceDecimal' => '100.00',
                'netMinor' => 10000, 'taxMinor' => 2200, 'grossMinor' => 12200,
            ]],
            'displayMetadata' => ['issuedOn' => '2026-04-01'],
        ];
        $artifact = $render->render($input);
        self::assertSame($digest, $artifact['outputDigest']);
        self::assertSame($pdf, base64_decode($artifact['bytesBase64'], true));

        $upd = $render->snapshot($input, 'upd_503_v1');
        self::assertTrue($upd['include_row_5b']);
        self::assertSame('АВ-42 от 2026-01-12', $upd['advance_invoice_refs']);
        self::assertSame('2020-03-15', $upd['seller']['ogrnip_issued_date']);
        self::assertSame(1, $upd['status']);
        self::assertCount(1, $transport->calls);
    }

    #[Group('typst')]
    public function test_templates_render_pdf_and_upd_contains_row_5b_and_ip_registration_date(): void
    {
        $templates = dirname(__DIR__, 4).'/files/DocumentTemplates/resources/typst/billing';
        $scratch = sys_get_temp_dir().'/p83-typst-'.bin2hex(random_bytes(8));
        mkdir($scratch, 0700);
        try {
            $party = ['name' => 'Поставщик', 'inn' => '123456789012', 'kpp' => '', 'address' => 'Москва',
                'ogrn_or_ogrnip' => '123456789012345', 'ogrnip_issued_date' => '2020-03-15'];
            file_put_contents($scratch.'/snapshot.json', json_encode([
                'number' => 'П83-1', 'date' => '2026-04-01', 'status' => 1, 'seller' => $party, 'buyer' => $party,
                'include_row_5b' => true, 'advance_invoice_refs' => 'АВ-42 от 2026-01-12',
                'rows' => ['1', 'Лицензия', '1', '100.00', '100.00', '22%', '22.00', '122.00'],
                'total' => '122.00', 'tax' => '22.00',
            ], JSON_THROW_ON_ERROR));
            foreach (['upd_503_v1', 'act_v1', 'proforma_v1', 'invoice_v1'] as $template) {
                $source = file_get_contents($templates.'/'.$template.'.typ');
                self::assertDoesNotMatchRegularExpression('/\bplugin\s*\(/', $source);
                file_put_contents($scratch.'/source.typ', $source);
                $process = new Process([getenv('FLEXCRM_TYPST_BIN') ?: 'typst', 'compile', '--pdf-standard', 'a-2b',
                    '--root', $scratch, $scratch.'/source.typ', $scratch.'/result.pdf']);
                $process->mustRun();
                self::assertStringStartsWith('%PDF-', file_get_contents($scratch.'/result.pdf'));
                if ($template === 'upd_503_v1') {
                    $text = new Process(['pdftotext', $scratch.'/result.pdf', '-']);
                    $text->mustRun();
                    self::assertStringContainsString('(5б)', $text->getOutput());
                    self::assertStringContainsString('АВ-42', $text->getOutput());
                    self::assertStringContainsString('2020-03-15', $text->getOutput());
                }
            }
        } finally {
            foreach (glob($scratch.'/*') as $path) {
                unlink($path);
            }
            rmdir($scratch);
        }
    }

    private static function wireContext(WireHeaderConfig $header): WireContext
    {
        return WireContext::fromClaims([
            'account_id' => '01900000-0000-7000-8000-000000000001', 'incarnation' => 'test',
            'scope_id' => '01900000-0000-7000-8000-000000000002', 'scope_mode' => 'scoped',
            'actor_id' => '01900000-0000-7000-8000-000000000003',
            'active_role_id' => '01900000-0000-7000-8000-000000000004', 'active_role_slug' => 'billing',
            'role_revision' => 1, 'policy_epoch' => 1, 'access_epoch' => 1, 'org_epoch' => 1,
            'issuer_cell' => 'central', 'audience_cell' => 'files', 'issued_at_unix_ms' => 0,
            'nonce' => '0000000000000000', 'hop_count' => 0,
        ], $header);
    }
}
