<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;

Route::get('/ready', static fn () => response()->json([
    'status' => 'ready',
    'cell' => 'control-plane',
]));
