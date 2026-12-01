<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction\Application;

use FlexCrm\Verticals\Construction\Infrastructure\Eloquent\ConstructionRepository;
use Illuminate\Database\ConnectionInterface;

final readonly class ManageObjectHandler
{
    public function __construct(private ConstructionRepository $repository) {}

    public function create(array $input): string
    {
        $values = array_intersect_key($input, array_flip(['code', 'name', 'object_kind', 'contract_amount_excl_vat_minor']));
        return $this->repository->write('cns.object.create', $values, static fn (ConnectionInterface $db): string =>
            ConstructionRepository::table($db, 'objects')->insertGetId($values + [
                'company_id' => $db->scalar("SELECT current_setting('flexcrm.company_id')"),
            ]));
    }

    public function update(string $id, array $input): bool
    {
        $values = array_intersect_key($input, array_flip(['name', 'object_kind', 'contract_amount_excl_vat_minor']));
        return $this->repository->write('cns.object.edit', $values, static fn (ConnectionInterface $db): bool =>
            ConstructionRepository::table($db, 'objects')->where('id', $id)->update($values) === 1);
    }
}
