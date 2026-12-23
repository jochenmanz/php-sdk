<?php

declare(strict_types=1);

namespace Dapr\Tests\Grpc\Internal\Http2;

use Closure;
use Dapr\Concurrency\Concurrent;
use PHPUnit\Framework\TestCase;

abstract class ConnectionTestCase extends TestCase
{
    /** @return resource */
    protected static function fileWith(string $bytes): mixed
    {
        $name = tempnam(sys_get_temp_dir(), 'dapr') ?: self::fail('No temporary file');
        file_put_contents($name, $bytes);
        $file = fopen($name, 'r') ?: self::fail('The file cannot be read');
        unlink($name);

        return $file;
    }

    protected function inTask(Closure $call): mixed
    {
        return Concurrent::all($call)[0];
    }

    /** Lets both sides handle what has been sent. */
    protected function settle(): void
    {
        for ($round = 0; $round < 5; $round++) {
            \Dapr\Concurrency\Internal\Scheduler::get()->pump();
        }
    }
}
