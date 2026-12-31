<?php

declare(strict_types=1);

use FlexCrm\Box\Http\BoxHealthController;
use Illuminate\Support\Facades\Route;

Route::get('/health', BoxHealthController::class);
