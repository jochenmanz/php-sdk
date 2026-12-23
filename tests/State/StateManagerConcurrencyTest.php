<?php

declare(strict_types=1);

namespace Dapr\Tests\State;

use Dapr\Client\Handlers\StateHandler;
use Dapr\Concurrency\Concurrent;
use Dapr\Concurrency\Internal\Scheduler;
use Dapr\Consistency\Consistency;
use Dapr\Tests\Mocks\VirtualSidecar;
use Dapr\State\Attributes\StateStore;
use Dapr\State\StateManager;
use PHPUnit\Framework\TestCase;

#[StateStore('store', Consistency::StrongFirstWrite)]
final class StoredVisits
{
    public int $visits = 0;
}

final class StateManagerConcurrencyTest extends TestCase
{
    public function testAnOlderSaveDoesNotSpendTheEtagsOfAFresherLoad(): void
    {
        $sidecar = new VirtualSidecar(['store' => 5, 'bulk' => 1]);
        Scheduler::get()->attach($sidecar);
        $manager = new StateManager(new StateHandler($sidecar));
        $object = new StoredVisits();
        $manager->loadObject($object);

        Concurrent::all(static fn() => $manager->saveObject($object), static fn() => $manager->loadObject($object));
        $sidecar->bodies = [];
        $manager->saveObject($object);

        self::assertCount(1, $sidecar->bodies);
        self::assertStringContainsString('"etag":"e-visits"', $sidecar->bodies[0], 'Fresh ETag should be sent again');
    }
}
