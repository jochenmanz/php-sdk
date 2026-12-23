<?php

declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';

use Dapr\Actors\AbstractActor;
use Dapr\Actors\ActorReference;
use Dapr\Actors\ActorWorker;
use Dapr\Actors\Attributes\ActorInterface;
use Dapr\Actors\Reminder;
use Dapr\AppCallback\DaprAppBuilder;
use Dapr\Client\DaprClient;
use Dapr\Client\JobFailurePolicy;
use Dapr\Concurrency\Concurrent;
use PHPUnit\Framework\TestCase;

#[ActorInterface]
interface UnreliableApi
{
    public function attempts(): int;
}

final class UnreliableActor extends AbstractActor implements UnreliableApi
{
    /** @var array<string, int> by reminder */
    public static array $attempts = [];

    #[\Override]
    public function attempts(): int
    {
        return count(self::$attempts);
    }

    #[\Override]
    public function remind(string $name, Reminder $data): void
    {
        self::$attempts[$name] = (self::$attempts[$name] ?? 0) + 1;
        if (self::$attempts[$name] < 6) {
            throw new RuntimeException('not yet');
        }
    }
}

/**
 * Dapr repeats a failed reminder three times by default.
 */
class ReminderFailurePolicyIntegrationTest extends TestCase
{
    /** @var array<string, string|false> */
    private array $environment = [];

    #[\Override]
    protected function setUp(): void
    {
        // The sidecar for actor streams
        foreach (['HTTP' => '3501', 'GRPC' => '3511'] as $protocol => $default) {
            $this->environment["DAPR_{$protocol}_PORT"] = getenv("DAPR_{$protocol}_PORT");
            putenv("DAPR_{$protocol}_PORT=" . (getenv("DAPR_TEST_ACTOR_{$protocol}_PORT") ?: $default));
        }
        UnreliableActor::$attempts = [];
    }

    #[\Override]
    protected function tearDown(): void
    {
        foreach ($this->environment as $name => $value) {
            putenv($value === false ? $name : "{$name}={$value}");
        }
    }

    public function testThePolicyDecidesHowOftenAFailedReminderIsRepeated(): void
    {
        $client = DaprClient::create(timeout: 20.0);
        $client->sidecar->awaitStarted(maxAttempts: 30);
        $type = 'Unreliable' . bin2hex(random_bytes(4));
        $worker = ActorWorker::inProcess(
            new DaprAppBuilder()->daprClient($client)->actors([$type => UnreliableActor::class])->build(),
        );

        Concurrent::race(
            static fn() => Concurrent::all($worker->run(...), static function () use ($client, $worker, $type): void {
                while (!in_array($type, array_column($client->metadata->get()->actors, 'type'), true)) {
                    Concurrent::delay(0.1);
                }
                $actor = new ActorReference('a', $type);
                $now = new DateInterval('PT0S');
                $client->actor->createReminder($actor, new Reminder('patient', $now, failurePolicy: JobFailurePolicy::constant('0.1s', 9)));
                $client->actor->createReminder($actor, new Reminder('dropped', $now, failurePolicy: JobFailurePolicy::drop()));
                while ((UnreliableActor::$attempts['patient'] ?? 0) < 6 || !array_key_exists('dropped', UnreliableActor::$attempts)) {
                    Concurrent::delay(0.05);
                }
                Concurrent::delay(1.5); // longer than the default pause between two attempts
                $worker->stop();
            }),
            static function (): void {
                Concurrent::delay(45.0);
                self::fail('Expected six attempts within 45 seconds, got ' . json_encode(UnreliableActor::$attempts));
            },
        );

        self::assertEquals(['patient' => 6, 'dropped' => 1], UnreliableActor::$attempts);
    }
}
