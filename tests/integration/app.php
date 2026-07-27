<?php

declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';

use Dapr\Actors\Actor;
use Dapr\Actors\ActorState;
use Dapr\Actors\Attributes\DaprType;
use Dapr\Actors\Reminder;
use Dapr\Actors\Timer;
use Dapr\App;
use Dapr\Client\AppId;
use Dapr\Client\Handlers\InvokeHandler;
use Dapr\Client\Handlers\PubSubHandler;
use Dapr\Consistency\StrongFirstWrite;
use Dapr\Consistency\StrongLastWrite;
use Dapr\PubSub\Subscription;
use Dapr\PubSub\Topic;
use Dapr\State\Attributes\StateStore;
use Dapr\State\StateItem;
use Dapr\State\TransactionalState;
use Psr\Http\Message\ServerRequestInterface;

#[DaprType('SimpleActor')]
interface ISimpleActor
{
    public function increment(int $amount = 1): void;

    public function getCount(): int;

    public function setObject(SimpleObject $object): void;

    public function getObject(): SimpleObject;

    public function aFunction(): bool;
}

class SimpleObject
{
    public string $foo = '';
    /** @var array */
    public array $bar = [];
}

class SimpleActorState extends ActorState
{
    public int $count = 0;
    public ?SimpleObject $complex_object = null;
}

#[DaprType('SimpleActor')]
class SimpleActor extends Actor
{
    public function __construct(
        protected string $id,
        private readonly SimpleActorState $state,
    ) {
        parent::__construct($id);
    }

    public function remind(string $name, Reminder $data): void
    {
    }

    public function increment(int $amount = 1): void
    {
        $this->state->count += $amount;
    }

    public function getCount(): int
    {
        return $this->state->count ?? 0;
    }

    public function setObject(SimpleObject $object): void
    {
        $this->state->complex_object = $object;
    }

    public function getObject(): SimpleObject
    {
        return $this->state->complex_object;
    }

    public function aFunction(): bool
    {
        return true;
    }
}

#[StateStore('store', StrongLastWrite::class)]
class TState extends TransactionalState
{
    public string $with_initial = 'initial';
    public ?string $without_initial = null;
    public ?object $complex = null;
}

function assert_test(string $name, bool $passed, string $message = ''): array
{
    return ['name' => $name, 'passed' => $passed, 'message' => $message];
}

$app = App::create(configure: function (\DI\ContainerBuilder $builder): void {
    $builder->addDefinitions([
        'dapr.actors' => [SimpleActor::class],
        'dapr.subscriptions' => [
            new Subscription('pubsub', 'test_topic', '/testsub'),
        ],
    ]);
});

$app->get('/test/actors', function (\Dapr\Actors\Generators\ProxyFactory $proxyFactory): array {
    $tests = [];
    $actorId = 'test-actor-' . uniqid('', true);

    /** @var ISimpleActor $proxy */
    $proxy = $proxyFactory->getGenerator(ISimpleActor::class, 'SimpleActor')->getProxy($actorId);

    $proxy->increment(1);
    $proxy->increment(2);
    $count = $proxy->getCount();
    $tests[] = assert_test('increment', $count === 3, "Expected 3, got {$count}");

    $obj = new SimpleObject();
    $obj->foo = 'bar';
    $obj->bar = ['baz'];
    $proxy->setObject($obj);
    $getObject = $proxy->getObject();
    $tests[] = assert_test('setObject/getObject', $getObject->foo === 'bar', 'Object not set correctly');

    $reminderResult = $proxy->createReminder(new Reminder(
        'test-reminder',
        new \DateInterval('PT1S'),
        ['amount' => 1],
        new \DateInterval('PT5S'),
    ));
    $tests[] = assert_test('createReminder', $reminderResult === true, 'Failed to create reminder');

    $timerResult = $proxy->createTimer(new Timer(
        'test-timer',
        new \DateInterval('PT1S'),
        new \DateInterval('PT1S'),
        'callback',
    ));
    $tests[] = assert_test('createTimer', $timerResult === true, 'Failed to create timer');

    $aResult = $proxy->aFunction();
    $tests[] = assert_test('aFunction', $aResult === true, 'aFunction returned false');

    $allPassed = !in_array(false, array_column($tests, 'passed'), true);

    return ['passed' => $allPassed, 'tests' => $tests];
});

$app->get('/test/state', function (\Dapr\State\StateManager $stateManager): array {
    $tests = [];
    $key = 'test-key-' . uniqid('', true);

    $stateManager->saveState('store', new StateItem($key, 'hello'));
    $item = $stateManager->getState('store', $key);
    $tests[] = assert_test('save/get', $item->value === 'hello', "Expected 'hello', got '{$item->value}'");

    $stateManager->deleteKeys('store', [$key]);
    $item = $stateManager->getState('store', $key);
    $tests[] = assert_test('delete', $item->value === null, 'State not deleted');

    $allPassed = !in_array(false, array_column($tests, 'passed'), true);

    return ['passed' => $allPassed, 'tests' => $tests];
});

$app->get('/test/state/concurrency', function (\Dapr\Client\Handlers\StateHandler $stateHandler): array {
    $tests = [];
    $key = 'concurrency-test-' . uniqid('', true);

    $stateHandler->saveState('store', $key, 'first', new StrongFirstWrite());
    $item = $stateHandler->getState('store', $key);
    $tests[] = assert_test('firstWrite', $item === 'first', "Expected 'first', got '{$item}'");

    $stateHandler->saveState('store', $key, 'last', new StrongLastWrite());
    $item = $stateHandler->getState('store', $key);
    $tests[] = assert_test('lastWrite', $item === 'last', "Expected 'last', got '{$item}'");

    $allPassed = !in_array(false, array_column($tests, 'passed'), true);

    return ['passed' => $allPassed, 'tests' => $tests];
});

$app->get('/test/state/transactions', function (
    \Dapr\Client\Handlers\StateHandler $stateHandler,
    \Psr\Log\LoggerInterface $logger,
    \Dapr\Serialization\ISerializer $serializer,
    \Dapr\Deserialization\IDeserializer $deserializer,
): array {
    $tests = [];

    $state = new class($stateHandler, $logger, $serializer, $deserializer) extends TState {
        public function __construct(
            \Dapr\Client\Handlers\StateHandler $stateHandler,
            \Psr\Log\LoggerInterface $logger,
            \Dapr\Serialization\ISerializer $serializer,
            \Dapr\Deserialization\IDeserializer $deserializer,
        ) {
            parent::__construct($stateHandler, $logger, $serializer, $deserializer);
        }
    };

    $state->begin();
    $state->with_initial = 'modified';
    $state->without_initial = 'new_value';
    $state->commit();

    $state2 = new class($stateHandler, $logger, $serializer, $deserializer) extends TState {
        public function __construct(
            \Dapr\Client\Handlers\StateHandler $stateHandler,
            \Psr\Log\LoggerInterface $logger,
            \Dapr\Serialization\ISerializer $serializer,
            \Dapr\Deserialization\IDeserializer $deserializer,
        ) {
            parent::__construct($stateHandler, $logger, $serializer, $deserializer);
        }
    };
    $state2->begin();
    $tests[] = assert_test('transaction_upsert', $state2->with_initial === 'modified', "Expected 'modified', got '{$state2->with_initial}'");
    $tests[] = assert_test('transaction_new_field', $state2->without_initial === 'new_value', "Expected 'new_value', got '{$state2->without_initial}'");

    $allPassed = !in_array(false, array_column($tests, 'passed'), true);

    return ['passed' => $allPassed, 'tests' => $tests];
});

$app->get('/test/pubsub', function (PubSubHandler $pubSubHandler, \Psr\Log\LoggerInterface $logger): array {
    $tests = [];

    $topic = new Topic('pubsub', 'test_topic', $pubSubHandler, $logger);

    $receivedFile = sys_get_temp_dir() . '/pubsub_received.json';
    if (file_exists($receivedFile)) {
        unlink($receivedFile);
    }

    $testId = uniqid('', true);
    $result = $topic->publish(['message' => 'hello', 'test_id' => $testId]);
    $tests[] = assert_test('publish', $result === true, 'Failed to publish event');

    $received = false;
    for ($i = 0; $i < 20; $i++) {
        usleep(500000);
        if (file_exists($receivedFile)) {
            $receivedData = json_decode((string) file_get_contents($receivedFile), true);
            if (!empty($receivedData)) {
                $received = true;
                break;
            }
        }
    }
    $tests[] = assert_test('receive', $received, 'Subscriber did not receive event');

    $allPassed = !in_array(false, array_column($tests, 'passed'), true);

    return ['passed' => $allPassed, 'tests' => $tests];
});

$app->get('/test/invoke', function (InvokeHandler $invokeHandler): array {
    $tests = [];

    $response = $invokeHandler->invokeMethod('POST', new AppId('dev'), 'say_something', ['message' => 'hello']);
    $body = json_decode((string) $response->getBody()->getContents(), true);
    $tests[] = assert_test('invoke_say_something', ($body['echo'] ?? '') === 'hello', "Expected echo 'hello', got '" . ($body['echo'] ?? '') . "'");

    $response = $invokeHandler->invokeMethod('POST', new AppId('dev'), 'test_json', ['value' => 42]);
    $body = json_decode((string) $response->getBody()->getContents(), true);
    $tests[] = assert_test('invoke_test_json', ($body['doubled'] ?? 0) === 84, 'Expected doubled 84, got ' . ($body['doubled'] ?? ''));

    $allPassed = !in_array(false, array_column($tests, 'passed'), true);

    return ['passed' => $allPassed, 'tests' => $tests];
});

$app->post('/say_something', function (ServerRequestInterface $request): array {
    $body = json_decode((string) $request->getBody()->getContents(), true);
    return ['echo' => $body['message'] ?? ''];
});

$app->post('/test_json', function (ServerRequestInterface $request): array {
    $body = json_decode((string) $request->getBody()->getContents(), true);
    return ['doubled' => ($body['value'] ?? 0) * 2];
});

$app->get('/test/binding', function (): array {
    $tests = [];

    $cronFile = sys_get_temp_dir() . '/cron_received.json';
    if (file_exists($cronFile)) {
        unlink($cronFile);
    }

    $received = false;
    for ($i = 0; $i < 10; $i++) {
        usleep(1500000);
        if (file_exists($cronFile)) {
            $receivedData = json_decode((string) file_get_contents($cronFile), true);
            if (!empty($receivedData)) {
                $received = true;
                break;
            }
        }
    }
    $tests[] = assert_test('cron_binding', $received, 'Cron binding did not fire');

    $allPassed = !in_array(false, array_column($tests, 'passed'), true);

    return ['passed' => $allPassed, 'tests' => $tests];
});

$app->post('/cron', function (ServerRequestInterface $request): array {
    $body = $request->getBody()->getContents();
    $data = json_decode((string) $body, true) ?? ['data' => (string) $body];

    file_put_contents(sys_get_temp_dir() . '/cron_received.json', json_encode($data));

    return ['status' => 'ok'];
});

$app->post('/testsub', function (ServerRequestInterface $request): array {
    $body = $request->getBody()->getContents();
    $data = json_decode((string) $body, true) ?? ['data' => (string) $body];

    file_put_contents(sys_get_temp_dir() . '/pubsub_received.json', json_encode($data));

    return ['status' => 'ok'];
});

$app->get('/do_tests', function (InvokeHandler $invokeHandler): array {
    $results = [];
    $testRoutes = [
        'test/actors',
        'test/state',
        'test/state/concurrency',
        'test/state/transactions',
        'test/pubsub',
        'test/invoke',
        'test/binding',
    ];

    foreach ($testRoutes as $route) {
        try {
            $response = $invokeHandler->invokeMethod('GET', new AppId('dev'), $route);
            $body = json_decode((string) $response->getBody()->getContents(), true);
            $results[$route] = $body;
        } catch (\Throwable $e) {
            $results[$route] = ['passed' => false, 'error' => $e->getMessage()];
        }
    }

    $allPassed = true;
    foreach ($results as $result) {
        if (!($result['passed'] ?? false)) {
            $allPassed = false;
            break;
        }
    }

    return ['passed' => $allPassed, 'results' => $results];
});

$app->setEmitter(new \Dapr\Http\SapiEmitter());
$app->start();
