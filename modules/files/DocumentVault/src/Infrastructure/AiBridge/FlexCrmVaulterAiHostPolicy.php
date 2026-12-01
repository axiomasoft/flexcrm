<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\AiBridge;

use DateTimeImmutable;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Vaulter\Ai\Core\Contracts\HostPolicy;
use Vaulter\Ai\Core\Data\{CallContext, HostProfile, ResourceEntry};
use Vaulter\Ai\Core\Enums\ApprovalMode;
use Vaulter\Ai\Core\Persistence\ConfigHostPolicy;

final readonly class FlexCrmVaulterAiHostPolicy implements HostPolicy
{
    private const COMMANDS = ['text.replace_exact@1', 'text.insert_block@1', 'text.delete_block@1', 'sheet.fill_formula@1'];

    public function __construct(
        private OfficeExecutionScope $scope,
        private TariffEntitlementRestriction $tariffs,
        private OfficeAccessAuthority $authority,
        private ConfigHostPolicy $config,
        private OfficeRateCard $rates,
    ) {}

    public function profile(CallContext $context): HostProfile
    {
        $principal = $this->scope->current();
        $this->tariffs->assert($principal, $context);
        $profile = $this->config->profile($context);
        $connection = $profile->providerConnection ?? throw new AccessDeniedHttpException('office_model_unavailable');
        $card = $this->rates->verifiedSnapshot($principal, $connection);
        $now = new DateTimeImmutable();
        if ($card->entry === null || $now < $card->validFrom || $now >= $card->validUntil) {
            throw new AccessDeniedHttpException('office_rate_card_unavailable');
        }

        return new HostProfile(
            $profile->name, $profile->executor, $connection,
            array_values(array_intersect($profile->commands, self::COMMANDS)), ApprovalMode::Human,
            $profile->revision, $profile->maxTokens, $profile->maxCostMicros,
            $card->entry->textInputMicrosPerMillion, $card->entry->textOutputMicrosPerMillion,
        );
    }

    public function allowedCommands(CallContext $context, ResourceEntry $resource): array
    {
        $profile = $this->profile($context);
        if ($resource->writeMode === 'journal') {
            return [];
        }

        return array_values(array_filter($profile->commands, fn (string $command): bool =>
            $this->authority->allowsResource($this->scope->current(), $resource, $command)));
    }

    public function allowsCommand(CallContext $context, ResourceEntry $resource, string $command): bool
    {
        return in_array($command, $this->allowedCommands($context, $resource), true);
    }
}
