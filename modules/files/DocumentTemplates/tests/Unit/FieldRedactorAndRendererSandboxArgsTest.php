<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentTemplates\Tests\Unit;

use FlexChassis\Kernel\Database\TransactionState;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\DocumentTemplates\Application\Services\FieldRedactor;
use FlexCrm\Modules\DocumentTemplates\Infrastructure\Sandbox\RendererSandbox;
use FlexCrm\Modules\DocumentVault\Presentation\Http\Middleware\IdleTxGuard;
use Illuminate\Database\ConnectionInterface;
use PHPUnit\Framework\TestCase;

final class FieldRedactorAndRendererSandboxArgsTest extends TestCase
{
    public function testFieldRedactorStripsHiddenAndMasksMaskedFieldsAcrossSystemForms(): void
    {
        $redactor = new FieldRedactor();

        $policy = [
            'number' => 'read_only',
            'date' => 'read_only',
            'organization' => 'read_only',
            'counterparty' => 'read_only',
            'total' => 'read_write',
            'responsible' => 'read_only',
            'responsible_phone' => ['mode' => 'masked', 'mask_pattern' => 'phone_last4'],
            'responsible_email' => ['mode' => 'masked', 'mask_pattern' => 'email_domain'],
            'cost_price' => 'hidden',
            'margin_pct' => 'hidden',
            'rows' => 'read_only',
        ];

        foreach (['ks-2', 'ks-3', 'upd-5.03', 't-13', 'invoice'] as $formCode) {
            $payload = [
                'number' => 'DOC-001',
                'date' => '2026-12-04',
                'organization' => 'ООО Ромашка',
                'counterparty' => 'ООО Василёк',
                'total' => '150000.00',
                'responsible' => 'Иванов И.И.',
                'responsible_phone' => '+7 (999) 123-45-67',
                'responsible_email' => 'ivanov@romashka.ru',
                'cost_price' => '90000.00',
                'margin_pct' => '40%',
                'undeclared_secret' => 'MUST_BE_REMOVED',
                'rows' => ['1', $formCode, '150000.00'],
            ];

            $redacted = $redactor->redactPayload('commerce.invoice', $payload, $policy, ['number', 'date', 'total']);

            self::assertSame('DOC-001', $redacted['number']);
            self::assertSame('150000.00', $redacted['total']);
            self::assertSame('***4567', $redacted['responsible_phone']);
            self::assertSame('***@romashka.ru', $redacted['responsible_email']);
            self::assertArrayNotHasKey('cost_price', $redacted);
            self::assertArrayNotHasKey('margin_pct', $redacted);
            self::assertArrayNotHasKey('undeclared_secret', $redacted);

            $encoded = $redactor->encodeTypstPayloadInput('commerce.invoice', $payload, $policy);
            self::assertStringNotContainsString('90000.00', $encoded);
            self::assertStringNotContainsString('MUST_BE_REMOVED', $encoded);
            self::assertStringNotContainsString('ivanov@romashka.ru', $encoded);
        }
    }

    public function testFieldRedactorBlocksExplicitHiddenFieldInjectionIntoTypst(): void
    {
        $redactor = new FieldRedactor();

        try {
            $redactor->encodeTypstPayloadInput(
                'sales.deal',
                ['number' => 'D-1', 'salary' => '250000.00'],
                ['number' => 'read_only', 'salary' => 'hidden'],
                ['number', 'salary'],
            );
            self::fail('Expected FLS hidden field reference to be rejected.');
        } catch (DomainProblem $problem) {
            self::assertSame(403, $problem->httpStatus());
            self::assertSame('templates.fls_hidden_field_forbidden', $problem->errorCode);
        }
    }

    public function testRendererSandboxBuildsHardenedBwrapCommandsAndVerifiesCgroupV2Limits(): void
    {
        $sandbox = new RendererSandbox(
            idleTxGuard: static fn (?ConnectionInterface $db): null => IdleTxGuard::assertZeroTransactions($db),
        );

        $typstCmd = $sandbox->buildTypstCommand(
            '/work/render-root',
            'templates/ks-2.typ',
            '{"number":"KS-1"}',
            slotId: 8,
        );

        self::assertSame('env', $typstCmd[0]);
        self::assertSame('-i', $typstCmd[1]);
        self::assertContains('bwrap', $typstCmd);
        self::assertContains('--unshare-all', $typstCmd);
        self::assertContains('--new-session', $typstCmd);
        self::assertContains('--die-with-parent', $typstCmd);
        self::assertContains('--pdf-standard', $typstCmd);
        self::assertContains('a-2b', $typstCmd);
        self::assertContains('--root', $typstCmd);
        self::assertContains('payload={"number":"KS-1"}', $typstCmd);

        $typstCgroup = $sandbox->cgroupSpec('typst', 8);
        self::assertSame('/sys/fs/cgroup/flexcrm_render.slice', $typstCgroup['slice']);
        self::assertSame(6_442_450_944, $typstCgroup['slice_memory_max']);
        self::assertSame(5_368_709_120, $typstCgroup['slice_peak_budget']);
        self::assertSame(0, $typstCgroup['memory_swap_max']);
        self::assertSame(268_435_456, $typstCgroup['memory_max']);
        self::assertSame(32, $typstCgroup['pids_max']);
        self::assertSame(10, $typstCgroup['timeout_seconds']);

        $loCmd = $sandbox->buildLibreOfficeCommand(
            '/work/render-root',
            ['batch/a.docx', 'batch/b.docx', 'batch/c.docx', 'batch/d.docx'],
            slotId: 4,
        );
        self::assertSame('env', $loCmd[0]);
        self::assertSame('-i', $loCmd[1]);
        self::assertContains('bwrap', $loCmd);
        self::assertContains('-env:UserInstallation=file:///tmp/lo_profile_4', $loCmd);

        $loCgroup = $sandbox->cgroupSpec('libreoffice', 4);
        self::assertSame(805_306_368, $loCgroup['memory_max']);
        self::assertSame(64, $loCgroup['pids_max']);
        self::assertSame(45, $loCgroup['timeout_seconds']);

        $verified = $sandbox->verifyCgroupLimits('typst', 1, static fn (string $p): string => match ($p) {
            '/sys/fs/cgroup/flexcrm_render.slice/memory.max' => "6442450944\n",
            '/sys/fs/cgroup/flexcrm_render.slice/memory.swap.max' => "0\n",
            '/sys/fs/cgroup/flexcrm_render.slice/typst-1/memory.max' => "268435456\n",
            '/sys/fs/cgroup/flexcrm_render.slice/typst-1/memory.swap.max' => "0\n",
            '/sys/fs/cgroup/flexcrm_render.slice/typst-1/pids.max' => "32\n",
            default => '0',
        });
        self::assertSame(0, $verified['memory_swap_max']);
    }

    public function testRendererSandboxRejectsPathEscapeActiveTxAndQueueOverflow(): void
    {
        $sandbox = new RendererSandbox();

        // 1. Path traversal outside --root must fail closed
        foreach (['../etc/passwd', 'sub/../../secret.typ', '/etc/passwd'] as $badPath) {
            try {
                $sandbox->buildTypstCommand('/work/render-root', $badPath, '{}');
                self::fail('Expected path traversal outside --root to fail: '.$badPath);
            } catch (DomainProblem $problem) {
                self::assertSame('templates.template_security_violation', $problem->errorCode);
            }
        }

        // 2. LibreOffice queue depth > 16 returns 202 queued_async without invoking bwrap
        $invoked = false;
        $queued = $sandbox->renderLibreOfficeBatch(
            '/work/render-root',
            ['doc1.docx'],
            pendingQueueDepth: 17,
            executor: static function () use (&$invoked): string {
                $invoked = true;

                return '';
            },
        );
        self::assertFalse($invoked);
        self::assertSame(202, $queued['http_status']);
        self::assertSame('queued_async', $queued['status']);

        // 3. Batch > 4 .docx fails closed
        try {
            $sandbox->buildLibreOfficeCommand('/work/render-root', ['1.docx', '2.docx', '3.docx', '4.docx', '5.docx']);
            self::fail('Expected batch > 4 to fail.');
        } catch (DomainProblem $problem) {
            self::assertSame(422, $problem->httpStatus());
        }

        // 4. S04: Active transaction during sandbox render fails closed
        $activeDb = new class implements ConnectionInterface {
            public function table($table, $as = null) { return null; }
            public function raw($value) { return $value; }
            public function selectOne($query, $bindings = [], $useReadPdo = true) { return null; }
            public function scalar($query, $bindings = [], $useReadPdo = true) { return null; }
            public function select($query, $bindings = [], $useReadPdo = true, array $fetchUsing = []) { return []; }
            public function cursor($query, $bindings = [], $useReadPdo = true, array $fetchUsing = []) { yield from []; }
            public function insert($query, $bindings = []) { return true; }
            public function update($query, $bindings = []) { return 0; }
            public function delete($query, $bindings = []) { return 0; }
            public function statement($query, $bindings = []) { return true; }
            public function affectingStatement($query, $bindings = []) { return 0; }
            public function unprepared($query) { return true; }
            public function prepareBindings(array $bindings) { return $bindings; }
            public function transaction(\Closure $callback, $attempts = 1) { return $callback($this); }
            public function beginTransaction(): void {}
            public function commit(): void {}
            public function rollBack(): void {}
            public function transactionLevel(): int { return 1; }
            public function pretend(\Closure $callback) { return []; }
            public function getDatabaseName(): string { return 'test'; }
        };
        $txSandbox = new RendererSandbox(
            db: $activeDb,
            idleTxGuard: static fn (?ConnectionInterface $db): null => IdleTxGuard::assertZeroTransactions($db),
        );
        self::assertTrue(TransactionState::isOpen($activeDb));
        try {
            $txSandbox->renderTypst('sales.deal', '/work/render-root', 'ks-2.typ', ['number' => '1'], ['number' => 'read_only']);
            self::fail('Expected active TX to fail S04 guard.');
        } catch (DomainProblem $problem) {
            self::assertSame(503, $problem->httpStatus());
        }
    }

    public function testDockerfilePinsSupplyChainWithSha256AndRemovesAptLibreOfficeDuplicate(): void
    {
        $repoRoot = dirname(__DIR__, 5);
        $dockerfile = (string) file_get_contents($repoRoot.'/docker/app.Dockerfile');

        self::assertStringContainsString('ARG TYPST_VERSION=0.13.1', $dockerfile);
        self::assertStringContainsString('ARG LIBREOFFICE_VERSION=26.2.7.2', $dockerfile);
        self::assertStringContainsString('downloadarchive.documentfoundation.org', $dockerfile);
        self::assertStringContainsString('sha256sum --check --strict', $dockerfile);
        self::assertStringContainsString('bubblewrap', $dockerfile);
        self::assertStringNotContainsString('libreoffice-core-nogui', $dockerfile);
        self::assertStringNotContainsString('libreoffice-writer-nogui', $dockerfile);
        self::assertStringNotContainsString('libreoffice-calc-nogui', $dockerfile);
    }
}
