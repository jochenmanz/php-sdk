<?php

declare(strict_types=1);

namespace Dapr\Tests\Mocks\ActorSchedule;

enum TurnOutcome: string
{
    case Running = 'running';
    case Succeeded = 'succeeded';
    case Refused = 'refused';
    case Failed = 'failed';
    case Abandoned = 'abandoned';
}
