<?php

use Dapr\Actors\Reminder;
use Dapr\Actors\Timer;
use Dapr\App;
use Dapr\exceptions\Http\NotFound;
use FastRoute\RouteCollector;
use Fixtures\ActorClass;
use Dapr\Http\SapiEmitter;
use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Http\Message\ResponseInterface;

/**
 * Class AppTest
 */
class AppTest extends DaprTests
{
    public function testRouter()
    {
        $mockRouter = $this->createMock(RouteCollector::class);
        $this->createBuilder([RouteCollector::class => $mockRouter]);
        $app        = $this->container->get(App::class);
        $callback   = fn() => null;
        $withParam = fn($param) => [$param, '/', $callback];
        $mockRouter->expects($this->exactly(7))->method('addRoute')->willReturnOnConsecutiveCalls(
            $withParam('GET'),
            $withParam('POST'),
            $withParam('OPTIONS'),
            $withParam('PATCH'),
            $withParam(['GET', 'POST', 'PUT', 'DELETE', 'OPTIONS', 'PATCH']),
            $withParam('DELETE'),
            $withParam('PUT')
        );
        $app->get('/', $callback);
        $app->post('/', $callback);
        $app->options('/', $callback);
        $app->patch('/', $callback);
        $app->any('/', $callback);
        $app->delete('/', $callback);
        $app->put('/', $callback);
    }

    public function testHealth()
    {
        $emitter = $this->prepareApp();
        $app     = $this->container->get(App::class);
        $app->setEmitter($emitter);
        $this->setRequest('GET', '/healthz');
        $emitter->expects($this->once())->method('emit')->with(
            new Response(headers: ['Content-Type' => ['application/json']])
        );
        $app->start();
    }

    protected function prepareApp(): MockObject|SapiEmitter
    {
        $emitter = $this->createMock(SapiEmitter::class);
        $this->createBuilder(
            [
                SapiEmitter::class => $emitter,
                'dapr.actors'      => ['Test' => ActorClass::class],
            ]
        );

        return $emitter;
    }

    /**
     * @param $method
     * @param $uri
     */
    protected function setRequest($method, $uri, $body = null): void
    {
        $_SERVER['REQUEST_METHOD'] = $method;
        $_SERVER['REQUEST_URI']    = $uri;
        if ($body) {
            $o = fopen('php://input', 'w');
            fwrite($o, $body);
            fclose($o);
        }
    }

    public function testDeleteActor()
    {
        $emitter = $this->prepareApp();
        $app     = $this->container->get(App::class);
        $app->setEmitter($emitter);
        $emitter->expects($spy = $this->atLeastOnce())->method('emit');
        $this->setRequest('DELETE', '/actors/Test/123');
        $app->start();
        $this->assertBody($spy, new Response(headers: ['Content-Type' => ['application/json']], body: 'null'));
    }

    private function assertBody($spy, ResponseInterface $response)
    {
        $invocations = $this->getInvocations($spy);
        $factory     = $this->container->get(HttpFactory::class);
        $newBody    = $factory->createStream('');
        $newBody->rewind();
        $response->getBody()->rewind();
        /**
         * @var ResponseInterface $parameter
         */
        $parameter = $invocations[0]->parameters()[0];
        $parameter->getBody()->rewind();
        $this->assertSame($response->getBody()->getContents(), $parameter->getBody()->getContents());
        $this->assertEquals($response->withBody($newBody), $parameter->withBody($newBody));
    }

    protected function getInvocations($spy)
    {
        $reflectionClass = new ReflectionClass(get_class($spy));
        $parent           = $reflectionClass->getParentClass();

        $parentProps = [];

        foreach ($parent->getProperties() as $p) {
            $parentProps[$p->getName()] = $p->getValue($spy);
        }

        return $parentProps['invocations'];
    }

    public function testCallActor()
    {
        $emitter = $this->prepareApp();
        $app     = $this->container->get(App::class);
        $app->setEmitter($emitter);
        $emitter->expects($spy = $this->atLeastOnce())->method('emit');
        $this->setRequest('PUT', '/actors/Test/123/method/emptyFunc');
        $app->start();
        $this->assertBody($spy, new Response(headers: ['Content-Type' => ['application/json']], body: 'true'));
    }

    public function testRemindActor()
    {
        $emitter = $this->prepareApp();
        $app     = $this->container->get(App::class);
        $app->setEmitter($emitter);
        $emitter->expects($spy = $this->atLeastOnce())->method('emit');
        $this->setRequest('PUT', '/actors/Test/123/method/remind/reminder');
        $factory  = $this->container->get(HttpFactory::class);
        $reminder = json_encode((new Reminder('reminder', new DateInterval('PT1S'), 'test'))->toArray());
        $request  = $factory->createServerRequest('PUT', '/actors/Test/123/method/remind/reminder')->withBody(
            $factory->createStream($reminder)
        );
        $request->getBody()->rewind();
        $app->start($request);
        $this->assertBody($spy, new Response(headers: ['Content-Type' => ['application/json']]));
    }

    public function testActorTimer()
    {
        $emitter = $this->prepareApp();
        $app     = $this->container->get(App::class);
        $app->setEmitter($emitter);
        $emitter->expects($spy = $this->atLeastOnce())->method('emit');
        $factory  = $this->container->get(HttpFactory::class);
        $reminder = json_encode(
            (new Timer('reminder', new DateInterval('PT1S'), new DateInterval('PT1S'), 'emptyFunc'))->toArray()
        );
        $request  = $factory->createServerRequest('PUT', '/actors/Test/123/method/timer/a-timer')->withBody(
            $factory->createStream($reminder)
        );
        $request->getBody()->rewind();
        $app->start($request);
        $this->assertBody($spy, new Response(headers: ['Content-Type' => ['application/json']], body: 'true'));
    }

    public function testArrayResponse()
    {
        $emitter = $this->prepareApp();
        $emitter->expects($spy = $this->atLeastOnce())->method('emit');
        $app = $this->container->get(App::class);
        $app->setEmitter($emitter);
        $app->get('/test', fn() => ['code' => 203, 'body' => ['an' => 'array', 'was here']]);
        $this->setRequest('GET', '/test');
        $app->start();
        $this->assertBody(
            $spy,
            new Response(
                status: 203,
                headers: ['Content-Type' => ['application/json']],
                body: '{"an":"array","0":"was here"}'
            )
        );
    }

    public function testDaprResponse()
    {
        $emitter = $this->prepareApp();
        $emitter->expects($spy = $this->atLeastOnce())->method('emit');
        $app = $this->container->get(App::class);
        $app->setEmitter($emitter);
        $app->get('/test', fn() => new \Dapr\DaprResponse(204, 'some data', headers: ['custom' => 'header']));
        $this->setRequest('GET', '/test');
        $app->start();
        $this->assertBody(
            $spy,
            new Response(
                status: 204,
                headers: ['Content-Type' => ['application/json'], 'custom' => ['header']],
                body: '"some data"'
            )
        );
    }

    public function testAnyOutput()
    {
        $emitter = $this->prepareApp();
        $emitter->expects($spy = $this->atLeastOnce())->method('emit');
        $app = $this->container->get(App::class);
        $app->setEmitter($emitter);
        $app->get('/test', fn() => ['hello' => 'world']);
        $this->setRequest('GET', '/test');
        $app->start();
        $this->assertBody(
            $spy,
            new Response(
                status: 200,
                headers: ['Content-Type' => ['application/json']],
                body: '{"hello":"world"}'
            )
        );
    }

    public function testMethodNotAllowed() {
        $emitter = $this->prepareApp();
        $emitter->expects($spy = $this->atLeastOnce())->method('emit');
        $app = $this->container->get(App::class);
        $app->setEmitter($emitter);
        $app->get('/test', fn() => ['hello' => 'world']);
        $this->setRequest('OPTIONS', '/test');
        $app->start();
        $this->assertBody(
            $spy,
            new Response(
                status: 405,
                headers: ['Content-Type' => ['application/json'], 'Allow' => ['GET']]
            )
        );
    }

    public function testNotFound() {
        $emitter = $this->prepareApp();
        $emitter->expects($spy = $this->atLeastOnce())->method('emit');
        $app = $this->container->get(App::class);
        $app->setEmitter($emitter);
        $this->setRequest('GET', '/test');
        $app->start();
        $this->assertBody(
            $spy,
            new Response(
                status: 404,
                headers: ['Content-Type' => ['application/json']]
            )
        );
    }

    public function testNotFoundException() {
        $emitter = $this->prepareApp();
        $emitter->expects($spy = $this->atLeastOnce())->method('emit');
        $app = $this->container->get(App::class);
        $app->setEmitter($emitter);
        $app->get('/not-found', fn() => throw new NotFound());
        $this->setRequest('GET', '/not-found');
        $app->start();
        $this->assertBody(
            $spy,
            new Response(
                status: 404,
                headers: ['Content-Type' => ['application/json']]
            )
        );
    }
}
