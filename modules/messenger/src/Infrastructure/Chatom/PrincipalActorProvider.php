<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Infrastructure\Chatom;

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorProvider;
use Chatom\Actors\Enums\ActorKind;
use FlexCrm\Modules\Messenger\Domain\MessengerAccess;
use Illuminate\Http\Request;
use Ramsey\Uuid\Uuid;

final class PrincipalActorProvider implements ActorProvider
{
    public function type(): string
    {
        return 'user';
    }

    public function kind(): ActorKind
    {
        return ActorKind::Human;
    }

    public function resolveMany(array $ids): array
    {
        $actors = [];
        foreach ($ids as $id) {
            if (strlen($id) === 36 && Uuid::isValid($id)) {
                $actors[$id] = new PrincipalActor($id);
            }
        }

        return $actors;
    }

    public function recognizes(Actor $actor): bool
    {
        return $actor instanceof PrincipalActor;
    }

    public function fromRequest(Request $request): ?Actor
    {
        $access = $request->attributes->get(MessengerAccess::class);

        return $access instanceof MessengerAccess ? new PrincipalActor($access->actorId) : null;
    }
}
