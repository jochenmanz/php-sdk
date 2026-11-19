<?php

declare(strict_types=1);

// The app's routes/web.php for LaravelConfigurationRouteTest: a form behind the web group's CSRF check and a catch-all
// page, both loaded before the `then` callback of `withRouting()`.

use Fixtures\Laravel\AppFormController;
use Fixtures\Laravel\AppPageController;
use Illuminate\Support\Facades\Route;

Route::post('/app/form', AppFormController::class);
Route::get('/{page}', AppPageController::class)->where('page', '.*');
