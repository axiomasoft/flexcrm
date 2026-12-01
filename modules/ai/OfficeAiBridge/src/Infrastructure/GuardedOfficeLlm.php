<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OfficeAiBridge\Infrastructure;

use Closure;
use FlexCrm\Modules\AgentRuntime\Infrastructure\Agentools\PiiMaskingLlmPortDecorator;
use FlexCrm\Modules\DocumentVault\Infrastructure\AiBridge\{OfficeExecutionScope, TariffEntitlementRestriction};
use FlexCrm\Modules\OfficeAiBridge\Application\CurrentOfficeRun;
use Illuminate\Contracts\Container\Container;
use Vaulter\Ai\Core\Contracts\LlmPort;
use Vaulter\Ai\Core\Data\HostProfile;
use Vaulter\Ai\Core\Exceptions\OfficeException;

final readonly class GuardedOfficeLlm implements LlmPort
{
    public function __construct(
        private OfficeExecutionScope $scope,
        private TariffEntitlementRestriction $tariffs,
        private CurrentOfficeRun $run,
        private Container $container,
    ) {}

    public function stream(#[\SensitiveParameter] array $messages, array $tools, HostProfile $profile, Closure $cancelled): iterable
    {
        $principal = $this->scope->current();
        $this->tariffs->assert($principal, $principal->context);
        if ($cancelled()) {
            throw OfficeException::temporarilyUnavailable();
        }
        $llm = $this->container->makeWith(PiiMaskingLlmPortDecorator::class, ['run' => $this->run->get()]);
        $result = $llm->respond([
            'messages' => $messages,
            'tools' => array_values(array_map(static fn (string $name, array $tool): array =>
                ['name' => $name] + $tool, array_keys($tools), $tools)),
        ]);
        $this->tariffs->assert($principal, $principal->context);
        if ($cancelled()) {
            throw OfficeException::temporarilyUnavailable();
        }

        $deltas = $result['deltas'] ?? [$result['text'] ?? ''];
        if (!is_array($deltas) || array_filter($deltas, static fn (mixed $value): bool => !is_string($value)) !== []) {
            throw OfficeException::temporarilyUnavailable();
        }
        $text = implode('', $deltas);
        if (strlen($text) > 65_536 || !mb_check_encoding($text, 'UTF-8')) {
            throw OfficeException::temporarilyUnavailable();
        }
        if ($text !== '') {
            yield ['type' => 'textDelta', 'text' => $text];
        }
        $usage = $result['usage'] ?? [];
        if (is_int($usage['input_tokens'] ?? null) && is_int($usage['output_tokens'] ?? null)) {
            yield ['type' => 'usage', 'inputTokens' => $usage['input_tokens'], 'outputTokens' => $usage['output_tokens']];
        }
        $call = $result['tool_call'] ?? null;
        if ($call !== null) {
            if (!is_string($call['tool'] ?? null) || !isset($tools[$call['tool']]) || !is_array($call['input'] ?? null)) {
                throw OfficeException::resourceUnavailable();
            }
            yield [
                'type' => 'toolInputComplete', 'tool' => $call['tool'],
                'input' => json_encode((object) $call['input'], JSON_THROW_ON_ERROR),
            ];

            return;
        }
        yield ['type' => 'finish'];
    }
}
