<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Application\Actions;

use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexCrm\Modules\AccessControl\Contracts\AccessPipelinePort;
use FlexCrm\Modules\Calendar\Contracts\CaldavPasswordStore;
use FlexCrm\Modules\Calendar\Domain\CalendarProblem;
use Illuminate\Database\Connection;

final readonly class IssueCaldavPasswordAction
{
    public function __construct(private ScopedDatabasePort $database, private AccessPipelinePort $access, private CaldavPasswordStore $store) {}

    public function execute(): string
    {
        $grant = $this->access->prepare('cal.dav.use', []);
        $password = bin2hex(random_bytes(32));
        $hash = password_hash($password, PASSWORD_ARGON2ID);
        $this->access->execute($grant, function (Connection $db) use ($hash): void {
            if (!$this->store->replace($db, $this->database->scope(), $hash)) {
                throw CalendarProblem::missing();
            }
        });

        return $password;
    }
}
