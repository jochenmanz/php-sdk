<?php

declare(strict_types=1);

namespace App\Actors;

use Dapr\Actors\Actor;

/**
 * One sensor. Dapr lets one call at a time into it, so readings that arrive together are all counted.
 */
final class Sensor extends Actor implements SensorInterface
{
    #[\Override]
    public function report(Reading $reading): Summary
    {
        $state = $this->state(SensorState::class); // saved when the call returns
        $state->readings++;
        $state->sum += $reading->celsius;
        $state->highest = max($state->highest ?? $reading->celsius, $reading->celsius);
        $state->lastMeasuredAt = max($state->lastMeasuredAt ?? $reading->measuredAt, $reading->measuredAt);

        return $this->summary();
    }

    #[\Override]
    public function summary(): Summary
    {
        $state = $this->state(SensorState::class);

        return new Summary(
            sensor: $this->id,
            readings: $state->readings,
            highest: $state->highest,
            average: $state->readings === 0 ? null : round($state->sum / $state->readings, 1),
            lastMeasuredAt: $state->lastMeasuredAt,
        );
    }
}
