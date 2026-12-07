<?php

use Dapr\Workflow\Runtime\ActivityContext;
use Dapr\Workflow\Runtime\Registry;
use Dapr\Workflow\Runtime\WorkflowContext;

require_once __DIR__ . '/DaprTests.php';

class RegistryTest extends DaprTests
{
    public function testRegisterNamedOrchestrator()
    {
        $registry = new Registry();
        $fn = function () {};
        $registry->addNamedOrchestrator('MyWorkflow', $fn);

        $this->assertTrue($registry->hasOrchestrator('MyWorkflow'));
        $this->assertSame($fn, $registry->getOrchestrator('MyWorkflow'));
        $this->assertSame(['MyWorkflow'], $registry->getOrchestratorNames());
    }

    public function testRegisterNamedActivity()
    {
        $registry = new Registry();
        $fn = function () {};
        $registry->addNamedActivity('MyActivity', $fn);

        $this->assertTrue($registry->hasActivity('MyActivity'));
        $this->assertSame($fn, $registry->getActivity('MyActivity'));
        $this->assertSame(['MyActivity'], $registry->getActivityNames());
    }

    public function testDuplicateOrchestratorThrows()
    {
        $registry = new Registry();
        $registry->addNamedOrchestrator('Workflow', function () {});

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('already registered');
        $registry->addNamedOrchestrator('Workflow', function () {});
    }

    public function testDuplicateActivityThrows()
    {
        $registry = new Registry();
        $registry->addNamedActivity('Activity', function () {});

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('already registered');
        $registry->addNamedActivity('Activity', function () {});
    }

    public function testGetUnregisteredOrchestratorThrows()
    {
        $registry = new Registry();

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('not registered');
        $registry->getOrchestrator('NonExistent');
    }

    public function testEveryRegistryFailureIsADaprThrowable()
    {
        $registry = new Registry();
        $registry->addNamedOrchestrator('Taken', static function () {});
        $registry->addNamedActivity('Taken', static function () {});
        $failures = [
            'duplicate orchestrator' => static fn() => $registry->addNamedOrchestrator('Taken', static function () {}),
            'duplicate activity' => static fn() => $registry->addNamedActivity('Taken', static function () {}),
            'unknown orchestrator' => static fn() => $registry->getOrchestrator('Missing'),
            'unknown activity' => static fn() => $registry->getActivity('Missing'),
            'closure without a name' => static fn() => $registry->addOrchestrator(static function () {}),
            'frozen registry' => static function () use ($registry): void {
                $registry->freeze();
                $registry->addNamedActivity('Late', static function () {});
            },
        ];

        foreach ($failures as $name => $failure) {
            try {
                $failure();
                $this->fail("{$name} must fail.");
            } catch (\Dapr\Exceptions\DaprThrowable $thrown) {
                $this->assertInstanceOf(\Dapr\Workflow\Runtime\RegistryException::class, $thrown, $name);
            }
        }
    }

    public function testStaticCallableNameIncludesMethod()
    {
        $registry = new Registry();
        $registry->addOrchestrator([TestRegistryHelper::class, 'myOrchestrator']);

        $this->assertTrue($registry->hasOrchestrator('TestRegistryHelper.myOrchestrator'));
    }

    public function testStringCallableNotAccepted()
    {
        $registry = new Registry();

        $this->expectException(\TypeError::class);
        $registry->addNamedOrchestrator('NamedWorkflow', 'NamedWorkflow');
    }

    public function testTypedClosureOrchestratorIsRejectedWithNamingGuidance()
    {
        $registry = new Registry();

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('addNamedOrchestrator()');
        $registry->addOrchestrator(function (WorkflowContext $ctx) {});
    }

    public function testTypedClosureActivityIsRejectedWithNamingGuidance()
    {
        $registry = new Registry();

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('addNamedActivity()');
        $registry->addActivity(static fn(ActivityContext $ctx) => null);
    }

    public function testClosuresWithTheSameParameterTypeRegisterUnderTheirOwnNames()
    {
        $registry = new Registry();
        $registry->addNamedOrchestrator('First', function (WorkflowContext $ctx) {});
        $registry->addNamedOrchestrator('Second', function (WorkflowContext $ctx) {});

        $this->assertSame(['First', 'Second'], $registry->getOrchestratorNames());
    }

    public function testFreezePreventsRegistration()
    {
        $registry = new Registry();
        $registry->freeze();

        $this->assertTrue($registry->isFrozen());
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('frozen');
        $registry->addNamedOrchestrator('Test', function () {});
    }

    public function testDeprecatedMarkRunningStillFreezesTheRegistry()
    {
        $registry = new Registry();
        $registry->markRunning();

        $this->assertTrue($registry->isRunning());
        $this->assertTrue($registry->isFrozen());
    }
}

class TestRegistryHelper
{
    public static function myOrchestrator(): \Generator
    {
        yield from [];
    }
}
