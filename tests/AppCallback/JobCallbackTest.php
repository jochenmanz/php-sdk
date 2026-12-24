<?php

declare(strict_types=1);

namespace Dapr\Tests\AppCallback;

use Dapr\AppCallback\DaprAppBuilder;
use Dapr\Tests\Fixtures\AppCallback\RecordingJobHandler;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;

final class JobCallbackTest extends CallbackTestCase
{
    /** @return iterable<string, array{string, mixed}> */
    public static function payloads(): iterable
    {
        yield 'object' => ['{"task":"cleanup","retries":3}', ['task' => 'cleanup', 'retries' => 3]];
        yield 'text' => ['"sweep"', 'sweep'];
        yield 'none' => ['', null];
        // Dapr sends data that is no JSON as it is, still labelled application/json. A 400 would lose the trigger.
        yield 'not JSON' => ['rebuild the index', 'rebuild the index'];
    }

    #[DataProvider('payloads')]
    public function testAJobReceivesItsData(string $body, mixed $data): void
    {
        $job = new RecordingJobHandler();
        $handler = $this->handler(static fn(DaprAppBuilder $b) => $b->job('nightly', $job));

        $response = $handler->handle($this->request('POST', '/job/nightly', $body, ['Content-Type' => 'application/json']));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('', (string) $response->getBody());
        self::assertSame(['nightly', $data, $body], [$job->events[0]->name, $job->events[0]->data, $job->events[0]->body]);
    }

    public function testTheHandlerForAnyJobGetsTheJobsWithoutTheirOwn(): void
    {
        $named = new RecordingJobHandler();
        $any = new RecordingJobHandler();
        $handler = $this->handler(static fn(DaprAppBuilder $b) => $b->anyJob($any)->job('nightly', $named));

        $handler->handle($this->request('POST', '/job/nightly', '{}'));
        $handler->handle($this->request('POST', '/job/weekly', '{}'));

        self::assertSame(['nightly'], array_column($named->events, 'name'));
        self::assertSame(['weekly'], array_column($any->events, 'name'));
    }

    public function testAJobWithoutAHandlerAnswers404AndIsLoggedBecauseDaprDropsIt(): void
    {
        $response = $this->handler()->handle($this->request('POST', '/job/weekly', '{}'));

        self::assertSame(404, $response->getStatusCode());
        self::assertSame('ERR_JOB_HANDLER_NOT_FOUND', $this->json($response)['errorCode']);
        self::assertStringContainsString('weekly', $this->json($response)['message']);
        self::assertCount(1, $this->logger->errors());
    }

    public function testAnUnknownNameThatIsNoTextStillAnswersJson(): void
    {
        $response = $this->handler()->handle($this->request('POST', '/job/%FF', '{}'));

        self::assertSame(404, $response->getStatusCode());
        self::assertStringContainsString("\u{FFFD}", $this->json($response)['message']);
    }

    /** @return iterable<string, array{string, string}> job name, and the path the sidecar sends */
    public static function routableJobNames(): iterable
    {
        yield 'dots' => ['report.v2', '/job/report.v2'];
        yield 'space' => ['nightly report', '/job/nightly%20report'];
        yield 'not ASCII' => ['café', '/job/caf%C3%A9'];
        yield 'colon and at sign' => ['team:nightly@eu', '/job/team:nightly@eu'];
    }

    #[DataProvider('routableJobNames')]
    public function testAJobNameThatArrivesAsOnePathSegmentReachesItsHandler(string $name, string $path): void
    {
        $job = new RecordingJobHandler();
        $handler = $this->handler(static fn(DaprAppBuilder $b) => $b->job($name, $job));

        $handler->handle($this->request('POST', $path, '{}'));

        self::assertSame([$name], array_column($job->events, 'name'));
    }

    /** @return iterable<string, array{string}> */
    public static function unroutableJobNames(): iterable
    {
        yield 'slash' => ['group/nightly'];
        yield 'percent sign' => ['100%done'];
        yield 'question mark' => ['nightly?x=1'];
        yield 'hash' => ['nightly#top'];
        yield 'dots only' => ['..'];
        yield 'empty' => [''];
        yield 'control character' => ["night\nly"];
    }

    #[DataProvider('unroutableJobNames')]
    public function testAJobNameThatCannotArriveIsRefusedWhenTheHandlerIsBuilt(string $name): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('cannot be routed');

        $this->handler(static fn(DaprAppBuilder $b) => $b->job($name, new RecordingJobHandler()));
    }
}
