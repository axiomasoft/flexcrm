<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OfficeCollab\Contracts;

use FlexCrm\Modules\OfficeCollab\Domain\Revocation\FourVector;

final readonly class CollabTokenDto
{
    public function __construct(
        public string $token,
        public string $room,
        public int $exp,
        public string $jti,
        public string $scope,
        public FourVector $permissionsVersion,
        public string $url,
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'token' => $this->token, 'room' => $this->room, 'exp' => $this->exp, 'jti' => $this->jti,
            'scope' => $this->scope, 'permissions_version' => $this->permissionsVersion->toArray(),
            'url' => $this->url,
        ];
    }
}
