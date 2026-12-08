<?php

declare(strict_types=1);

use Illuminate\Filesystem\Filesystem;

$manifest = (new Filesystem())->json(dirname(__DIR__, 3).'/architecture/manifests/cells.json', JSON_THROW_ON_ERROR);

return [
    'cells' => array_column($manifest['cells'], 'id'),
    'control_plane_cell' => $manifest['control_plane_cell'],
];
