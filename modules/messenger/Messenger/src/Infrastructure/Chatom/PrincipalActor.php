<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Infrastructure\Chatom;

use Chatom\Actors\Contracts\Actor;

final readonly class PrincipalActor implements Actor
{
    public function __construct(private string $id) {}

    public function getChatomId(): string
    {
        return $this->id;
    }

    public function getChatomName(): string
    {
        return $this->id;
    }

    public function getChatomAvatar(): ?string
    {
        return null;
    }
}
