<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Spreadsheets\Infrastructure\Vaulter;

use FlexCrm\Modules\Spreadsheets\Contracts\SheetTarget;
use FlexCrm\Files\FilesDrivePrincipal;
use LogicException;
use Vaulter\Drive\Operations\DriveContext;

final readonly class FilesSheetTarget implements SheetTarget
{
    public function __construct(public DriveContext $driveContext, public string $node) {}

    public static function drive(SheetTarget $target): DriveContext
    {
        if (!$target instanceof self) {
            throw new LogicException('Spreadsheets require a Vaulter Drive target.');
        }

        return $target->driveContext;
    }

    public function driveId(): string
    {
        return $this->driveContext->driveId();
    }

    public function tenantId(): string
    {
        return $this->driveContext->operation->tenant->id;
    }

    public function actorId(): string
    {
        return $this->driveContext->actor->ref()->id;
    }

    public function actorType(): string
    {
        $actor = $this->driveContext->actor;
        $principal = $actor->authorizable();
        if ($principal instanceof FilesDrivePrincipal && $actor->ref()->type === FilesDrivePrincipal::class
            && $actor->ref()->id === $principal->getAuthIdentifier()) {
            return 'org_user';
        }

        return $actor->ref()->type;
    }

    public function nodeId(): string
    {
        return $this->node;
    }
}
