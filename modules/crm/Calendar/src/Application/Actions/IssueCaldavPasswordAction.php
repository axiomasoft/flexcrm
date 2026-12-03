<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Application\Actions;

use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexCrm\Modules\Access\Contracts\AccessPipeline;
use FlexCrm\Modules\Calendar\Contracts\CaldavPasswordStore;
use FlexCrm\Modules\Calendar\Contracts\CalendarCredentialRouting;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Calendar\Domain\Problems\CalendarProblems;
use Illuminate\Database\Connection;

final readonly class IssueCaldavPasswordAction
{
    public function __construct(private ScopedDatabasePort $database, private AccessPipeline $access, private CaldavPasswordStore $store,
        private CalendarCredentialRouting $routing) {}

    public function execute(): string
    {
        $grant = $this->access->prepare('cal.dav.use', [], input: []);
        $password = bin2hex(random_bytes(32));
        $scope = $this->database->run($this->database->scope(...));
        $this->routing->dav($password, $scope);
        $hash = password_hash($password, PASSWORD_ARGON2ID);
        $this->access->execute($grant, function (Connection $db) use ($hash): void {
            if (!$this->store->replace($db, $this->database->scope(), $hash)) {
                throw CalendarProblems::missing();
            }
        });

        return $password;
    }
}
