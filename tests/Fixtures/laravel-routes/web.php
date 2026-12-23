<?php

declare(strict_types=1);


use Dapr\Tests\Fixtures\Laravel\AppFormController;
use Dapr\Tests\Fixtures\Laravel\AppPageController;
use Illuminate\Support\Facades\Route;

Route::post('/app/form', AppFormController::class);
Route::get('/{page}', AppPageController::class)->where('page', '.*');
