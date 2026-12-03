<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Identity\Infrastructure;

use FlexCrm\Modules\Identity\Application\Actions\CreateIdentityAction;
use FlexCrm\Modules\Identity\Application\Actions\GetIdentityProfileAction;
use FlexCrm\Modules\Identity\Application\Actions\UpdateProfileAction;
use FlexCrm\Modules\Identity\Domain\Problems\IdentityProblems;
use FlexCrm\Modules\Identity\Infrastructure\Adapters\Argon2PasswordHasher;
use FlexCrm\Modules\Identity\Infrastructure\Adapters\OutboxIdentityEventPublisher;
use FlexCrm\Modules\Identity\Infrastructure\Adapters\PostgresTransactionManager;
use FlexCrm\Modules\Identity\Infrastructure\Adapters\SystemClock;
use FlexCrm\Modules\Identity\Infrastructure\Repositories\PostgresIdentityRepository;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use SensitiveParameter;

final readonly class IdentityService
{
    private PostgresIdentityRepository $repository;
    private CreateIdentityAction $createAction;
    private GetIdentityProfileAction $profileAction;
    private UpdateProfileAction $updateProfileAction;

    public function __construct(IdentityDatabase $database, IdentityEvents $events)
    {
        $this->repository = new PostgresIdentityRepository($database);
        $this->createAction = new CreateIdentityAction($this->repository, new Argon2PasswordHasher());
        $this->profileAction = new GetIdentityProfileAction($this->repository);
        $this->updateProfileAction = new UpdateProfileAction(
            new PostgresTransactionManager($database),
            $this->repository,
            new OutboxIdentityEventPublisher($database, $events),
            new SystemClock(),
            $this->profileAction,
        );
    }

    public function create(string $email, string $name, ?string $phone, #[SensitiveParameter] ?string $password): string
    {
        return $this->createAction->execute($email, $name, $phone, $password);
    }

    public function active(Connection $db): Builder
    {
        return $this->repository->active($db);
    }

    public function findByEmail(string $email): ?object
    {
        return $this->repository->findActiveByEmail($email);
    }

    public function lock(Connection $db, string $identity): object
    {
        return $this->repository->active($db)->where('id', $identity)->lockForUpdate()->first()
            ?? throw IdentityProblems::forCode('unauthenticated', 401);
    }

    /** @return array<string, mixed> */
    public function profile(string $identity): array
    {
        return $this->profileAction->execute($identity);
    }

    /**
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     */
    public function updateProfile(string $identity, array $changes): array
    {
        return $this->updateProfileAction->execute($identity, $changes);
    }

    public static function hash(#[SensitiveParameter] string $password): string
    {
        return password_hash($password, PASSWORD_ARGON2ID);
    }
}
