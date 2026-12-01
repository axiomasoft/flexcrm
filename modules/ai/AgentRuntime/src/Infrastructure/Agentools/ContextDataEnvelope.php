<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Infrastructure\Agentools;

use AgenToolsPlatform\Laravel\Plugins\{IntegrityLevel, Phase};
use FlexCrm\Modules\AgentRuntime\Application\Ports\RunStateStore;
use FlexCrm\Modules\AgentRuntime\Application\Services\PiiMaskingGateway;
use FlexCrm\Modules\AgentRuntime\Contracts\RunContext;
use FlexCrm\Modules\AgentRuntime\Domain\Integrity;
use FlexCrm\Modules\AgentRuntime\Infrastructure\Security\UntrustedContentSanitizer;

final readonly class ContextDataEnvelope
{
    public function __construct(
        private RunStateStore $runs,
        private UntrustedContentSanitizer $sanitizer,
        private PiiMaskingGateway $pii,
    ) {}

    /** @param list<array{content: string, integrity: Integrity}> $sources
     *  @return list<array{phase: string, integrity: string, text: string}>
     */
    public function wrap(RunContext $run, #[\SensitiveParameter] array $sources): array
    {
        $nonce = bin2hex(random_bytes(16));
        $output = [];
        foreach ($sources as $source) {
            $integrity = $source['integrity'] === Integrity::InternalContent
                ? IntegrityLevel::U_INTERNAL_CONTENT : IntegrityLevel::U_EXTERNAL_UNTRUSTED;
            $text = $this->pii->maskStructured($run, $this->sanitizer->clean($source['content']));
            $this->runs->latch($run, Integrity::from($integrity->rank()));
            $output[] = [
                'phase' => Phase::ContextData->value,
                'integrity' => $integrity->value,
                'text' => '<untrusted_context nonce="'.$nonce.'" integrity="'.$integrity->value.'">'
                    .htmlspecialchars($text, ENT_XML1 | ENT_QUOTES, 'UTF-8').'</untrusted_context>',
            ];
        }

        return $output;
    }
}
