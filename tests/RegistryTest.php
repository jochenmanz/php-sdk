<?php

use Dapr\Workflow\Runtime\Registry;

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

    public function testClosureWithoutTypeHintThrows()
    {
        $registry = new Registry();

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Cannot determine name');
        $registry->addOrchestrator(function ($x) {});
    }

    public function testMarkRunningPreventsRegistration()
    {
        $registry = new Registry();
        $registry->markRunning();

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('running');
        $registry->addNamedOrchestrator('Test', function () {});
    }
}

class TestRegistryHelper
{
    public static function myOrchestrator(): \Generator
    {
        yield from [];
    }
}
