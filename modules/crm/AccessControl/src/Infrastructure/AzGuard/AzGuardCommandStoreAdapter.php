<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AccessControl\Infrastructure\AzGuard;

use AzGuard\AzGuard;
use AzGuard\Authorization\Internal\Authorizer;
use AzGuard\Kernel\Identity\SubjectRef;
use Closure;
use FlexChassis\Wire\Server\WireCall;
use FlexChassis\Wire\Server\WireCommandStore;
use FlexChassis\Wire\WireResult;
use FlexCrm\Modules\AccessControl\Application\Data\RoleMutationCommand;
use FlexCrm\Modules\AccessControl\Application\Data\RoleMutationOutcome;
use FlexCrm\Modules\AccessControl\Application\Ports\AccessCommandStorePort;
use FlexCrm\Modules\AccessControl\Contracts\PreparedAuthorization;
use Illuminate\Database\ConnectionInterface;
use LogicException;

final readonly class AzGuardCommandStoreAdapter implements AccessCommandStorePort
{
    public function __construct(
        private FlexCrmAccessContext $context,
        private AzGuard $azguard,
        private Authorizer $authorizer,
        private WireCommandStore $commands = new WireCommandStore('org', 'org_rest_wire_commands', false),
    ) {}

    public function withinAuthorityTransaction(PreparedAuthorization $auth, Closure $work): mixed
    {
        $panel = $this->azguard->panel('crm');

        return $this->context->within(function () use ($auth, $panel, $work): mixed {
            $this->context->admitPreparedMutation($auth);

            return $this->authorizer->withinAuthorityTransaction($panel->definition(), $work);
        });
    }

    public function touchPanel(PreparedAuthorization $auth): void
    {
        $panel = $this->azguard->panel('crm');
        $this->azguard->actingAs(SubjectRef::of($auth->principalType, $auth->principalId), $panel->touch(...));
    }

    public function tryLockCommand(object $db, RoleMutationCommand $command): void
    {
        assert($db instanceof ConnectionInterface);
        assert($command->rawCall instanceof WireCall);
        $this->commands->tryLock($db, $command->rawCall);
    }

    public function observeReplay(object $db, RoleMutationCommand $command): ?RoleMutationOutcome
    {
        assert($db instanceof ConnectionInterface);
        assert($command->rawCall instanceof WireCall);
        $previous = $this->commands->observeReplay($db, $command->rawCall);
        if ($previous === null) {
            return null;
        }
        $status = $previous->data->status ?? throw new LogicException('Access command receipt has no response status.');
        $body = isset($previous->data->body)
            ? json_decode(json_encode($previous->data->body, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR)
            : null;

        return new RoleMutationOutcome((int) $status, $body, $previous->replayed);
    }

    public function rememberOutcome(object $db, RoleMutationCommand $command, RoleMutationOutcome $outcome): void
    {
        assert($db instanceof ConnectionInterface);
        assert($command->rawCall instanceof WireCall);
        $payload = $outcome->body === null
            ? (object) ['status' => $outcome->status]
            : (object) ['status' => $outcome->status, 'body' => $outcome->body];
        $this->commands->remember($db, $command->rawCall, WireResult::applied($payload));
    }
}
