<?php

declare(strict_types=1);

use App\Actors\SensorInterface;
use Dapr\Actors\ActorProxy;
use Illuminate\Support\Facades\Route;

/** Laravel asks the same actor that the Rust app reports to. */
Route::get('/sensors/{id}', static function (ActorProxy $actors, string $id): array {
    $summary = $actors->get(SensorInterface::class, $id)->summary();

    return [
        'readings' => $summary->readings,
        'highest' => $summary->highest,
        'average' => $summary->average,
        'lastMeasuredAt' => $summary->lastMeasuredAt?->format(DATE_ATOM),
    ];
});
