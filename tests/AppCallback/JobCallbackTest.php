<?php

declare(strict_types=1);

namespace Dapr\Tests\AppCallback;

use Dapr\AppCallback\BindingEvent;
use Dapr\AppCallback\DaprAppBuilder;
use Dapr\Actors\ObjectFactory;
use Dapr\AppCallback\JobEvent;
use Dapr\Exceptions\Internal\NotFound;
use Dapr\Tests\Fixtures\AppCallback\CountingFactory;
use Dapr\Tests\Fixtures\AppCallback\RecordingBindingHandler;
use Dapr\Tests\Fixtures\AppCallback\RecordingJobHandler;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use stdClass;

final class JobCallbackTest extends CallbackTestCase
{
    public function testANamedJobReceivesItsDecodedDataAndRawBody(): void
    {
        $job = new RecordingJobHandler();
        $handler = $this->handler(static fn(DaprAppBuilder $b) => $b->job('nightly', $job));
        // The sidecar sends the JSON of the job's google.protobuf.Value.
        $body = '{"task":"cleanup","retries":3,"dryRun":false}';

        $response = $handler->handle($this->request('POST', '/job/nightly', $body, [
            'Content-Type' => 'application/json',
            'traceparent' => '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01',
            'dapr-api-token' => 's3cret',
        ]));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('', (string) $response->getBody());
        self::assertCount(1, $job->events);
        self::assertSame('nightly', $job->events[0]->name);
        self::assertSame(['task' => 'cleanup', 'retries' => 3, 'dryRun' => false], $job->events[0]->data);
        self::assertSame($body, $job->events[0]->body);
    }

    public function testAScalarValueBodyIsDecoded(): void
    {
        $job = new RecordingJobHandler();
        $handler = $this->handler(static fn(DaprAppBuilder $b) => $b->job('nightly', $job));

        $handler->handle($this->request('POST', '/job/nightly', '"sweep"'));
        $handler->handle($this->request('POST', '/job/nightly', '[1,2]'));

        self::assertSame('sweep', $job->events[0]->data);
        self::assertSame([1, 2], $job->events[1]->data);
    }

    public function testAJobWithoutDataArrivesWithAnEmptyBodyAndNullData(): void
    {
        $job = new RecordingJobHandler();
        $handler = $this->handler(static fn(DaprAppBuilder $b) => $b->job('nightly', $job));

        $response = $handler->handle($this->request('POST', '/job/nightly', '', ['Content-Type' => 'application/json']));

        self::assertSame(200, $response->getStatusCode());
        self::assertNull($job->events[0]->data);
        self::assertSame('', $job->events[0]->body);
    }

    public function testAJobBodyThatIsNotJsonReachesTheHandlerAsTheRawString(): void
    {
        // Any payload that is not a google.protobuf.Value is sent as raw bytes, still labelled application/json.
        $job = new RecordingJobHandler();
        $handler = $this->handler(static fn(DaprAppBuilder $b) => $b->job('nightly', $job));

        $response = $handler->handle($this->request('POST', '/job/nightly', 'rebuild the index', [
            'Content-Type' => 'application/json',
        ]));

        self::assertSame(
            200,
            $response->getStatusCode(),
            'Must return 200 rather than 400 for non-JSON payloads',
        );
        self::assertSame('rebuild the index', $job->events[0]->data);
        self::assertSame('rebuild the index', $job->events[0]->body);
    }

    public function testTheNamedHandlerWinsOverTheCatchAll(): void
    {
        $named = new RecordingJobHandler();
        $catchAll = new RecordingJobHandler();
        $handler = $this->handler(static function (DaprAppBuilder $b) use ($named, $catchAll): void {
            $b->anyJob($catchAll)->job('nightly', $named);
        });

        $handler->handle($this->request('POST', '/job/nightly', '{}'));

        self::assertCount(1, $named->events);
        self::assertSame([], $catchAll->events);
    }

    public function testTheCatchAllHandlesAJobWithoutANamedHandler(): void
    {
        $named = new RecordingJobHandler();
        $catchAll = new RecordingJobHandler();
        $handler = $this->handler(static function (DaprAppBuilder $b) use ($named, $catchAll): void {
            $b->job('nightly', $named)->anyJob($catchAll);
        });

        $response = $handler->handle($this->request('POST', '/job/weekly', '{"week":46}'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame([], $named->events);
        self::assertSame('weekly', $catchAll->events[0]->name);
        self::assertSame(['week' => 46], $catchAll->events[0]->data);
    }

    public function testAJobWithoutAnyHandlerAnswers404JobHandlerNotFound(): void
    {
        $handler = $this->handler(static fn(DaprAppBuilder $b) => $b->job('nightly', new RecordingJobHandler()));

        $response = $handler->handle($this->request('POST', '/job/weekly', '{}'));

        self::assertSame(404, $response->getStatusCode());
        self::assertSame('application/json', $response->getHeaderLine('Content-Type'));
        self::assertSame('ERR_JOB_HANDLER_NOT_FOUND', $this->json($response)['errorCode']);
        self::assertStringContainsString('weekly', $this->json($response)['message']);
        self::assertSame(
            1,
            $this->logger->errorCount(),
            'Missing job handler must be logged because the scheduler drops the trigger without retrying',
        );
    }

    public function testJobsAreServedWhenNoHandlerIsRegistered(): void
    {
        $response = $this->handler()->handle($this->request('POST', '/job/nightly', '{}'));

        self::assertSame(404, $response->getStatusCode());
        self::assertSame('ERR_JOB_HANDLER_NOT_FOUND', $this->json($response)['errorCode']);
    }

    public function testAThrowingJobHandlerAnswers500(): void
    {
        $handler = $this->handler(static fn(DaprAppBuilder $b) => $b->job(
            'nightly',
            new RecordingJobHandler(new RuntimeException('disk full')),
        ));

        $response = $handler->handle($this->request('POST', '/job/nightly', '{}'));

        self::assertSame(500, $response->getStatusCode());
        self::assertSame(['errorCode' => 'ERR_CALLBACK_FAILED', 'message' => 'Callback failed'], $this->json($response));
        self::assertSame(1, $this->logger->errorCount());
    }

    public function testAJobHandlerExceptionWithAnHttpMeaningStillAnswers500(): void
    {
        $handler = $this->handler(static fn(DaprAppBuilder $b) => $b->anyJob(new RecordingJobHandler(new NotFound('gone'))));

        $response = $handler->handle($this->request('POST', '/job/nightly', '{}'));

        self::assertSame(
            500,
            $response->getStatusCode(),
            'Must return 500 rather than 404 so the scheduler applies the retry policy',
        );
        self::assertSame('ERR_CALLBACK_FAILED', $this->json($response)['errorCode']);
    }

    public function testAJobNameWithPercentEncodedCharactersReachesTheHandlerDecoded(): void
    {
        $job = new RecordingJobHandler();
        $handler = $this->handler(static fn(DaprAppBuilder $b) => $b->anyJob($job));

        $handler->handle($this->request('POST', '/job/nightly%20report', '{}'));
        $handler->handle($this->request('POST', '/job/caf%C3%A9', '{}'));

        self::assertSame('nightly report', $job->events[0]->name);
        self::assertSame('café', $job->events[1]->name);
    }

    public function testADecodedJobNameFindsItsNamedHandler(): void
    {
        $job = new RecordingJobHandler();
        $handler = $this->handler(static fn(DaprAppBuilder $b) => $b->job('nightly report', $job));

        $handler->handle($this->request('POST', '/job/nightly%20report', '{}'));

        self::assertCount(1, $job->events);
    }

    public function testAStringJobHandlerIsResolvedLazilyAndExactlyOnce(): void
    {
        $job = new RecordingJobHandler();
        $resolver = new CountingFactory($job);
        $handler = $this->handler(static fn(DaprAppBuilder $b) => $b
            ->objectFactory($resolver)
            ->job('nightly', 'nightly.handler'));
        self::assertSame([], $resolver->requested, 'Handler must not resolve at build time');

        $handler->handle($this->request('POST', '/job/nightly', '{}'));
        $handler->handle($this->request('POST', '/job/nightly', '{}'));

        self::assertSame(['nightly.handler'], $resolver->requested);
        self::assertCount(2, $job->events);
    }

    public function testAStringCatchAllIsResolvedOnceAcrossJobNames(): void
    {
        $job = new RecordingJobHandler();
        $resolver = new CountingFactory($job);
        $handler = $this->handler(static fn(DaprAppBuilder $b) => $b->objectFactory($resolver)->anyJob('any.job'));

        $handler->handle($this->request('POST', '/job/a', '{}'));
        $handler->handle($this->request('POST', '/job/b', '{}'));

        self::assertSame(['any.job'], $resolver->requested);
        self::assertSame(['a', 'b'], array_map(static fn(JobEvent $e): string => $e->name, $job->events));
    }

    public function testAResolvedObjectThatIsNotAJobHandlerAnswers500(): void
    {
        $handler = $this->handler(static fn(DaprAppBuilder $b) => $b
            ->objectFactory(new CountingFactory(new stdClass()))
            ->job('nightly', 'not.a.job.handler'));

        $response = $handler->handle($this->request('POST', '/job/nightly', '{}'));

        self::assertSame(500, $response->getStatusCode());
        self::assertSame('ERR_CALLBACK_FAILED', $this->json($response)['errorCode']);
    }

    public function testAResolverFailureAnswers500(): void
    {
        $handler = $this->handler(static fn(DaprAppBuilder $b) => $b
            ->objectFactory(new class implements ObjectFactory {
                #[\Override]
                public function make(string $class, array $parameters = []): object
                {
                    throw new RuntimeException("unknown service {$class}");
                }
            })
            ->job('nightly', 'missing.service'));

        $response = $handler->handle($this->request('POST', '/job/nightly', '{}'));

        self::assertSame(500, $response->getStatusCode());
        self::assertSame('Callback failed', $this->json($response)['message']);
    }

    public function testOnlyPostTriggersAJob(): void
    {
        $handler = $this->handler(static fn(DaprAppBuilder $b) => $b->anyJob(new RecordingJobHandler()));

        $response = $handler->handle($this->request('GET', '/job/nightly'));

        self::assertSame(405, $response->getStatusCode());
        self::assertSame('POST', $response->getHeaderLine('Allow'));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function unroutableJobNames(): array
    {
        return [
            'slash splits the path' => ['group/nightly'],
            'leading slash is stripped by the sidecar' => ['/nightly'],
            'percent is read as an escape' => ['100%done'],
            'encoded slash' => ['a%2Fb'],
            'question mark starts the query' => ['nightly?x=1'],
            'hash starts the fragment' => ['nightly#top'],
            'dot segment' => ['.'],
            'dot-dot segment' => ['..'],
            'empty name' => [''],
            'control character' => ["night\nly"],
        ];
    }

    #[DataProvider('unroutableJobNames')]
    public function testAJobNameThatCannotArriveAsOnePathSegmentIsRejectedWhenTheHandlerIsBuilt(string $name): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('cannot be routed');

        $this->handler(static fn(DaprAppBuilder $b) => $b->job($name, new RecordingJobHandler()));
    }

    /**
     * @return array<string, array{string, string}> job name => path the sidecar sends
     */
    public static function routableJobNames(): array
    {
        return [
            'plain' => ['nightly-report_2', '/job/nightly-report_2'],
            'dots inside the name' => ['report.v2', '/job/report.v2'],
            'space is escaped by the HTTP client' => ['nightly report', '/job/nightly%20report'],
            'non-ASCII is escaped by the HTTP client' => ['café', '/job/caf%C3%A9'],
            'colon and at sign' => ['team:nightly@eu', '/job/team:nightly@eu'],
        ];
    }

    #[DataProvider('routableJobNames')]
    public function testAJobNameThatArrivesAsOnePathSegmentReachesItsNamedHandler(string $name, string $path): void
    {
        $job = new RecordingJobHandler();
        $handler = $this->handler(static fn(DaprAppBuilder $b) => $b->job($name, $job));

        $response = $handler->handle($this->request('POST', $path, '{}'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame($name, $job->events[0]->name);
    }

    public function testTwoHandlersForOneJobNameAreRejectedWhenTheHandlerIsBuilt(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('nightly');

        $this->handler(static function (DaprAppBuilder $b): void {
            $b->job('nightly', new RecordingJobHandler());
            $b->job('nightly', new RecordingJobHandler());
        });
    }

    public function testTwoCatchAllHandlersAreRejectedWhenTheHandlerIsBuilt(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->handler(static function (DaprAppBuilder $b): void {
            $b->anyJob(new RecordingJobHandler());
            $b->anyJob(new RecordingJobHandler());
        });
    }

    public function testBindingsAndJobsServeSideBySideAcrossRepeatedRequests(): void
    {
        $binding = new RecordingBindingHandler();
        $job = new RecordingJobHandler();
        $handler = $this->handler(static function (DaprAppBuilder $b) use ($binding, $job): void {
            $b->binding('cron', $binding)->job('nightly', $job);
        });

        for ($i = 1; $i <= 2; ++$i) {
            self::assertSame(200, $handler->handle($this->request('OPTIONS', '/cron'))->getStatusCode());
            self::assertSame(200, $handler->handle($this->request('POST', '/cron', (string) $i))->getStatusCode());
            self::assertSame(200, $handler->handle($this->request('POST', '/job/nightly', (string) $i))->getStatusCode());
        }

        self::assertSame([1, 2], array_map(static fn(BindingEvent $e): mixed => $e->data, $binding->events));
        self::assertSame([1, 2], array_map(static fn(JobEvent $e): mixed => $e->data, $job->events));
    }
}
