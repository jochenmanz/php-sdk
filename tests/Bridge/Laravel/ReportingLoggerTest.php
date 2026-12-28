<?php

declare(strict_types=1);

namespace Dapr\Tests\Bridge\Laravel;

use Dapr\Bridge\Laravel\Internal\ReportingLogger;
use Dapr\Tests\Fixtures\AppCallback\TopicLogger;
use DomainException;
use Illuminate\Contracts\Debug\ExceptionHandler;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class ReportingLoggerTest extends TestCase
{
    /** The handler writes an exception to the log itself, so it would be there twice. */
    #[TestWith(['error', true])]
    #[TestWith(['critical', true])]
    #[TestWith(['warning', false], 'a retry that may still succeed')]
    public function testAnExceptionIsEitherReportedOrLogged(string $level, bool $isReported): void
    {
        $failure = new DomainException('no');
        $handler = $this->createMock(ExceptionHandler::class);
        $handler->expects($isReported ? self::once() : self::never())->method('report')->with($failure);
        $log = new TopicLogger();

        new ReportingLogger($log, static fn(): ExceptionHandler => $handler)->log($level, 'event {id} failed', ['id' => 7, 'exception' => $failure]);

        self::assertSame([[$level, 'event {id} failed', $isReported ? ['id' => 7] : ['id' => 7, 'exception' => $failure]]], $log->records);
    }

    public function testAnExceptionThatCannotBeReportedIsLogged(): void
    {
        $failure = new DomainException('no');
        $log = new TopicLogger();

        new ReportingLogger($log, static fn(): never => throw new \RuntimeException('tracker is down'))->error('failed', ['exception' => $failure]);

        self::assertSame(['message' => 'tracker is down', 'exception' => $failure], $log->records[1][2]);
    }
}
