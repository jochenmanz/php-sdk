<?php

declare(strict_types=1);

use Dapr\Actors\AbstractActor;
use Dapr\Actors\Reminder;
use Dapr\Bridge\Laravel\DaprServiceProvider;
use Dapr\Client\Transport\SidecarTransport;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use Orchestra\Testbench\TestCase;

/** Sets a reminder as soon as it is activated, through the helper `AbstractActor` brings. */
#[\Dapr\Actors\Attributes\ActorInterface]
interface LaravelReminderActorApi
{
    public function run(): string;
}

final class LaravelReminderActor extends AbstractActor implements LaravelReminderActorApi
{
    #[\Override]
    public function getType(): string
    {
        return 'LaravelReminderDeclared';
    }

    #[\Override]
    public function onActivation(): void
    {
        $this->createReminder(new Reminder('wake', new DateInterval('PT1M'), data: null));
    }

    public function run(): string
    {
        return 'ran';
    }
}

/** Stands in for the sidecar: records each outbound call and accepts it. */
final class LaravelRecordingTransport implements SidecarTransport
{
    /** @var list<array{string, string}> */
    public array $requests = [];

    #[\Override]
    public function request(string $method, string $path, array $options = []): PromiseInterface
    {
        $this->requests[] = [$method, $path];

        return Create::promiseFor(new Response(204));
    }
}

/**
 * The runtime the Laravel provider builds, reached through the app's HTTP kernel the way the sidecar calls it.
 */
final class LaravelHostedActorTest extends TestCase
{
    /**
     * @param \Illuminate\Foundation\Application $app
     *
     * @return list<class-string>
     */
    #[\Override]
    protected function getPackageProviders($app): array
    {
        return [DaprServiceProvider::class];
    }

    /**
     * @param \Illuminate\Foundation\Application $app
     */
    #[\Override]
    protected function resolveApplicationConfiguration($app): void
    {
        parent::resolveApplicationConfiguration($app);

        $app['config']->set('dapr', [
            'actors' => [['class' => LaravelReminderActor::class, 'type' => 'LaravelReminderAlias']],
            'actors_config' => ['cache_class' => \Dapr\Actors\Cache\MemoryCache::class],
        ]);
    }

    /**
     * Runs after the provider registered its own transport, so the provider's handlers send through the recorder.
     *
     * @param \Illuminate\Foundation\Application $app
     */
    #[\Override]
    protected function defineEnvironment($app): void
    {
        $app->singleton(
            SidecarTransport::class,
            static fn(): LaravelRecordingTransport => new LaravelRecordingTransport(),
        );
    }

    public function testTheHostedRuntimeGivesOnActivationRemindersTheRegisteredAliasAndId(): void
    {
        $response = $this->call(
            'PUT',
            '/actors/LaravelReminderAlias/lar-1/method/run',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            '',
        );

        self::assertSame('"ran"', $response->getContent());
        self::assertSame(
            [['POST', '/v1.0/actors/LaravelReminderAlias/lar-1/reminders/wake']],
            $this->app->make(SidecarTransport::class)->requests,
        );
    }
}
