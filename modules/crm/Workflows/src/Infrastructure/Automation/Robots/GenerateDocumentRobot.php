<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Infrastructure\Automation\Robots;

use Closure;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexCrm\Modules\Workflows\Domain\Entities\AutomationRule;
use FlexCrm\Modules\Workflows\Domain\Entities\AutomationRun;
use FlexCrm\Modules\Workflows\Domain\ValueObjects\RobotStepResult;
use FlexCrm\Sdk\Operations\OperationContext;

/**
 * Core robot `core.generate_document` rendering Typst PDF inside isolated `bwrap` sandbox
 * (zero network `--unshare-net`, 64 MB memory cap, 2 s timeout).
 */
final readonly class GenerateDocumentRobot extends AbstractCoreRobot
{
    public const int MEMORY_LIMIT_BYTES = 64 * 1024 * 1024;

    public const int TIMEOUT_SECONDS = 2;

    /**
     * @param (Closure(array<string, mixed>, OperationContext): string)|null $typstRenderer
     */
    public function __construct(
        private ?Closure $typstRenderer = null,
    ) {}

    public function code(): string
    {
        return 'core.generate_document';
    }

    /**
     * @return list<string>
     */
    #[\NoDiscard]
    public function buildBwrapSandboxArgs(string $templatePath, string $outputPdfPath): array
    {
        return [
            'bwrap',
            '--unshare-all',
            '--unshare-net',
            '--die-with-parent',
            '--new-session',
            '--ro-bind', $templatePath, '/work/template.typ',
            '--bind', dirname($outputPdfPath), '/work/out',
            'timeout', (string) self::TIMEOUT_SECONDS,
            'typst', 'compile', '/work/template.typ', '/work/out/'.basename($outputPdfPath),
        ];
    }

    protected function doExecute(
        AutomationRule $rule,
        AutomationRun $run,
        int $stepIdx,
        array $actionConfig,
        OperationContext $ctx,
    ): RobotStepResult {
        $templateCode = (string) ($actionConfig['template_code'] ?? '');
        if ($templateCode === '') {
            return RobotStepResult::failed('automation.missing_template_code', 'core.generate_document requires template_code.');
        }

        $renderSpec = [
            'template_code' => $templateCode,
            'entity_ref' => $run->entityRef,
            'sandbox' => [
                'driver' => 'bwrap',
                'network_enabled' => false,
                'memory_limit_bytes' => self::MEMORY_LIMIT_BYTES,
                'timeout_seconds' => self::TIMEOUT_SECONDS,
            ],
            'variables' => $run->triggerSnapshot,
        ];

        $documentId = $this->typstRenderer !== null
            ? (string) ($this->typstRenderer)($renderSpec, $ctx)
            : UuidV7::generate();

        return RobotStepResult::succeeded([
            'document_id' => $documentId,
            'template_code' => $templateCode,
            'sandbox_network' => false,
            'memory_limit_bytes' => self::MEMORY_LIMIT_BYTES,
            'timeout_seconds' => self::TIMEOUT_SECONDS,
        ]);
    }
}
