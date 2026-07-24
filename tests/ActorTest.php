<?php

use Dapr\Actors\ActorConfig;
use Dapr\Actors\ActorReference;
use Dapr\Actors\ActorRuntime;
use Dapr\Actors\Attributes\DaprType;
use Dapr\Actors\Generators\CachedGenerator;
use Dapr\Actors\Generators\FileGenerator;
use Dapr\Actors\Generators\IGenerateProxy;
use Dapr\Actors\Generators\ProxyFactory;
use Dapr\Actors\IActor;
use Dapr\Actors\Reminder;
use Dapr\Actors\Timer;
use Dapr\exceptions\DaprException;
use Dapr\exceptions\Http\NotFound;
use Dapr\exceptions\SaveStateFailure;
use Dapr\State\FileWriter;
use DI\DependencyException;
use DI\NotFoundException;
use Fixtures\ActorClass;
use Fixtures\ITestActor;
use GuzzleHttp\Psr7\Response;
use JetBrains\PhpStorm\ArrayShape;
use JetBrains\PhpStorm\Pure;

use PHPUnit\Framework\Attributes\DataProvider;

use function DI\autowire;

require_once __DIR__ . '/DaprTests.php';
require_once __DIR__ . '/Fixtures/Actor.php';
require_once __DIR__ . '/Fixtures/BrokenActor.php';
require_once __DIR__ . '/Fixtures/GeneratedProxy.php';

/**
 * Class ActorTest
 */
class ActorTest extends DaprTests
{
    /**
     * @throws ReflectionException
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFound
     * @throws SaveStateFailure
     */
    public function testActorInvoke()
    {
        $id = uniqid();
        $this->registerActor('TestActor', ActorClass::class);
        $assert = $this->assertState(
            [
                ['upsert' => ['value', 'new value']],
            ],
            $id
        );
        $runtime = $this->container->get(ActorRuntime::class);
        $result = $runtime->resolveActor(
            new ActorReference(
                $id,
                'TestActor'
            ),
            fn($actor) => $runtime->doMethod($actor, 'aFunction', 'new value')
        );
        $this->assertSame(['new value'], $result);
        $assert();
    }

    /**
     * @param string $name
     * @param string|null $implementation
     *
     * @throws ReflectionException
     */
    private function registerActor(string $name, ?string $implementation = null)
    {
        if ($implementation === null) {
            $reflection = new ReflectionClass($name);
            $attr = $reflection->getAttributes(DaprType::class)[0];
            $implementation = $name;
            $name = $attr->newInstance()->type;
        }
        $config = [$name => $implementation];
        $this->container->set(
            ActorConfig::class,
            new class($config) extends ActorConfig {
                #[Pure] public function __construct(
                    array $actorNameToType = [],
                ) {
                    parent::__construct($actorNameToType);
                }
            }
        );
    }

    /**
     * @param $transactions
     * @param $id
     *
     * @throws DependencyException
     * @throws NotFoundException
     */
    private function assertState($transactions, $id)
    {
        $return = [];
        foreach ($transactions as $transaction) {
            foreach ($transaction as $operation => $transform) {
                [$key, $value] = $transform;
                $return[] = [
                    'operation' => $operation,
                    'request' => [
                        'key' => $key,
                        'value' => $value,
                    ],
                ];
            }
        }
        $stack = $this->getHttpClientStack(
            [
                new Response(201)
            ]
        );
        $client = $this->getNewClientWithHttp($stack->client);
        $this->container->set(\Dapr\Client\DaprClient::class, $client);
        return function () use ($stack, $id, $return) {
            $request = $this->getLastRequest($stack);
            $this->assertRequestUri("/v1.0/actors/TestActor/$id/state", $request);
            $this->assertRequestBody(json_encode($return), $request);
        };
    }

    /**
     * @throws DependencyException
     * @throws NotFound
     * @throws NotFoundException
     * @throws ReflectionException
     * @throws SaveStateFailure
     */
    public function testActorRuntime()
    {
        $id = uniqid();
        $this->registerActor(ActorClass::class);
        $assert = $this->assertState(
            [
                ['upsert' => ['value', 'new value']],
            ],
            $id
        );
        $runtime = $this->container->get(ActorRuntime::class);
        $result = $runtime->resolveActor(
            new ActorReference($id, 'TestActor'),
            fn($actor) => $runtime->doMethod($actor, 'aFunction', 'new value')
        );
        $this->assertSame(['new value'], $result);
        $runtime->resolveActor(new ActorReference($id, 'TestActor'), fn($actor) => $runtime->deactivateActor($actor, 'TestActor'));
        $assert();
    }

    #[ArrayShape([
        'Dynamic Mode' => "array",
        'Generated Mode' => "array",
        'Cached Mode' => "array",
        'Only Existing' => "array",
    ])] public static function getModes(): array
    {
        return [
            'Dynamic Mode' => [ProxyFactory::DYNAMIC],
            'Generated Mode' => [ProxyFactory::GENERATED],
            'Cached Mode' => [ProxyFactory::GENERATED_CACHED],
            'Only Existing' => [ProxyFactory::ONLY_EXISTING],
        ];
    }

    /**
     *
     * @param int $mode
     *
     * @throws DaprException
     * @throws DependencyException
     * @throws NotFoundException
     */
    #[DataProvider('getModes')]
    public function testActorProxy(int $mode)
    {
        $id = uniqid();

        $cacheDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . uniqid('dapr_test_cache_') . DIRECTORY_SEPARATOR;
        $this->createBuilder([CachedGenerator::class => autowire()->method('setCacheDir', $cacheDir)]);
        $type = uniqid('TestActor_');

        if ($mode === ProxyFactory::ONLY_EXISTING) {
            // make sure the actor has been loaded
            $this->getActorGenerator(
                ProxyFactory::GENERATED_CACHED,
                ITestActor::class,
                $type,
                $this->getNewClient()
            )->getProxy($id);
        }
        $stack = $this->getHttpClientStack(
            [
                new Response(
                    200, body: json_encode(
                           [
                               'dueTime' => '1s',
                               'period' => '10s',
                               'data' => '[0]'
                           ]
                       )
                ),
                new Response(200),
                new Response(200),
                new Response(204),
                new Response(204),
                new Response(200, body: '["true"]'),
                new Response(200, body: '["true"]'),
            ]
        );
        $client = $this->getNewClientWithHttp($stack->client);

        $getLastRequest = function () use ($stack) {
            static $id = 0;
            return $stack->history[$id++]['request'];
        };

        /**
         * @var ITestActor|IActor $proxy
         */
        $proxy = $this->getActorGenerator($mode, ITestActor::class, $type, $client)->getProxy($id);
        $this->assertSame($id, $proxy->getId());

        $reminder = $proxy->getReminder('reminder');
        $this->assertEquals(
            new Reminder('reminder', new DateInterval('PT1S'), [0], new DateInterval('PT10S')),
            $reminder
        );
        $request = $getLastRequest();
        $this->assertRequestBody('', $request);
        $this->assertRequestUri("/v1.0/actors/{$type}/{$id}/reminders/reminder", $request);
        $this->assertRequestMethod('GET', $request);

        $proxy->createTimer(
            new Timer('timer', new DateInterval('PT1S'), new DateInterval('PT1S'), 'callback')
        );
        $request = $getLastRequest();
        $this->assertRequestBody(
            json_encode(
                [
                    'dueTime' => '0h0m1s0us',
                    'period' => '0h0m1s0us',
                    'callback' => 'callback',
                    'data' => null
                ]
            ),
            $request
        );
        $this->assertRequestUri("/v1.0/actors/{$type}/{$id}/timers/timer", $request);
        $this->assertRequestMethod('POST', $request);

        $proxy->createReminder(
            new Reminder(
                'reminder', new DateInterval('PT1S'), data: null, period: new DateInterval('PT1S'), repetitions: 4
            )
        );
        $request = $getLastRequest();
        $this->assertRequestBody(
            json_encode(
                [
                    'dueTime' => '0h0m1s0us',
                    'period' => 'R4/PT1S',
                    'data' => 'null'
                ]
            ),
            $request
        );
        $this->assertRequestUri("/v1.0/actors/{$type}/{$id}/reminders/reminder", $request);
        $this->assertRequestMethod('POST', $request);

        $proxy->deleteTimer('timer');
        $request = $getLastRequest();
        $this->assertRequestUri("/v1.0/actors/$type/$id/timers/timer", $request);
        $this->assertRequestMethod('DELETE', $request);

        $proxy->deleteReminder('reminder');
        $request = $getLastRequest();
        $this->assertRequestUri("/v1.0/actors/$type/$id/reminders/reminder", $request);
        $this->assertRequestMethod('DELETE', $request);

        $result = $proxy->aFunction(null);
        $this->assertSame(['true'], $result);
        $request = $getLastRequest();
        $this->assertRequestUri("/v1.0/actors/$type/$id/method/aFunction", $request);
        $this->assertRequestBody('null', $request);
        $this->assertRequestMethod('POST', $request);

        $result = $proxy->aFunction('ok');
        $this->assertSame(['true'], $result);
        $request = $getLastRequest();
        $this->assertRequestUri("/v1.0/actors/$type/$id/method/aFunction", $request);
        $this->assertRequestMethod('POST', $request);
        $this->assertRequestBody('"ok"', $request);
    }

    /**
     * @param int $mode
     * @param string $interface
     * @param string $type
     *
     * @return IGenerateProxy
     * @throws DependencyException
     * @throws NotFoundException
     */
    private function getActorGenerator(
        int $mode,
        string $interface,
        string $type,
        \Dapr\Client\DaprClient $client
    ): IGenerateProxy {
        $factory = new ProxyFactory($mode, $client);

        return $factory->getGenerator($interface, $type);
    }

    /**
     * @param $mode
     *
     * @throws DependencyException
     * @throws NotFoundException
     */
    #[DataProvider('getModes')]
    public function testCannotManuallyActivate($mode)
    {
        $id = uniqid();

        /**
         * @var ITestActor $proxy
         */
        $proxy = $this->getActorGenerator($mode, ITestActor::class, 'TestActor', $this->getNewClient())->getProxy(
            $id
        );
        $this->expectException(LogicException::class);
        $proxy->onActivation();
    }

    /**
     * @param $mode
     *
     * @throws DependencyException
     * @throws NotFoundException
     */
    #[DataProvider('getModes')]
    public function testCannotManuallyDeactivate($mode)
    {
        $id = uniqid();

        /**
         * @var ITestActor $proxy
         */
        $proxy = $this->getActorGenerator($mode, ITestActor::class, 'TestActor', $this->getNewClient())->getProxy(
            $id
        );
        $this->expectException(LogicException::class);
        $proxy->onDeactivation();
    }

    /**
     *
     * @param $mode
     *
     * @throws DependencyException
     * @throws NotFoundException
     */
    #[DataProvider('getModes')]
    public function testCannotManuallyRemind($mode)
    {
        $id = uniqid();

        /**
         * @var ITestActor|IActor $proxy
         */
        $proxy = $this->getActorGenerator($mode, ITestActor::class, 'TestActor', $this->getNewClient())->getProxy(
            $id
        );
        $this->expectException(LogicException::class);
        $proxy->remind('', new Reminder('', new DateInterval('PT10S'), ''));
    }

    /**
     * @throws DependencyException
     * @throws NotFoundException
     */
    public function testCachedGeneratorGenerates()
    {
		$this->markTestSkipped('Flaky test');
        $cacheDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'dapr-proxy-cache' . DIRECTORY_SEPARATOR;
        $cache = $cacheDir . 'dapr_proxy_GCached';
        if (file_exists($cache)) {
            unlink($cache);
        }
        $this->assertFalse(file_exists($cache), 'cache should be deleted');
        $proxy = $this->getActorGenerator(
            ProxyFactory::GENERATED_CACHED,
            ITestActor::class,
            'GCached',
            $this->getNewClient()
        );
        $proxy->getProxy('hi');
        $this->assertTrue(file_exists($cache), 'cache should exist: ' . $cache);
        unlink($cache);
    }

    /**
     * Take a snapshot of the generated class
     *
     * @throws DependencyException
     * @throws NotFoundException
     * @throws ReflectionException
     */
    public function testGeneratedClassIsCorrect()
    {
        $generatedClass = (string)FileGenerator::generate(ITestActor::class, $this->container);
        $takeSnapshot = false;
        if ($takeSnapshot) {
            FileWriter::write(__DIR__ . '/Fixtures/GeneratedProxy.php', $generatedClass);
        }
        $expectedProxy = file_get_contents(__DIR__ . '/Fixtures/GeneratedProxy.php');
        $this->assertSame($expectedProxy, $generatedClass);
    }
}
