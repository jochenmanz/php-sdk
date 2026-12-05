<?php

declare(strict_types=1);

use Dapr\Client\Handlers\StateHandler;
use Dapr\Concurrency\Concurrent;
use Dapr\Concurrency\Scheduler;
use Dapr\Consistency\Consistency;
use Dapr\Mocks\VirtualSidecar;
use Dapr\State\Attributes\StateStore;
use Dapr\State\StateManager;
use PHPUnit\Framework\TestCase;

#[StateStore('store', Consistency::StrongFirstWrite->value)]
final class StoredVisits
{
    public int $visits = 0;
}

/**
 * An older `saveObject()` that is still waiting while a newer `loadObject()` finishes.
 */
final class StateManagerConcurrencyTest extends TestCase
{
    public function testAnOlderSaveDoesNotSpendTheEtagsOfAFresherLoad(): void
    {
        // the save to /v1.0/state/store answers after 5 ticks, the bulk read after 1
        $sidecar = new VirtualSidecar(['store' => 5, 'bulk' => 1]);
        Scheduler::get()->attach($sidecar);
        $manager = new StateManager(new StateHandler($sidecar));
        $object = new StoredVisits();
        $manager->loadObject($object);

        Concurrent::all(static fn() => $manager->saveObject($object), static fn() => $manager->loadObject($object));
        $sidecar->bodies = [];
        $manager->saveObject($object);

        self::assertCount(1, $sidecar->bodies);
        self::assertStringContainsString('"etag":"e-visits"', $sidecar->bodies[0], 'the fresh ETag is sent again');
    }
}
