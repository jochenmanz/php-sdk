<?php

declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';

use Dapr\Client\DaprClient;
use Dapr\Exceptions\EtagConflict;
use Dapr\State\Attributes\StateStore;
use Dapr\State\StateManager;
use PHPUnit\Framework\TestCase;

#[StateStore('statestore')]
final class StoredTotals
{
    public int $placed = 0;
    public array $items = [];
    public ?string $note = 'none';
}

final class StateIntegrationTest extends TestCase
{
    public function testAStateObjectIsLoadedAsItWasSaved(): void
    {
        $manager = new StateManager(DaprClient::create()->state);
        $prefix = 'totals-' . bin2hex(random_bytes(8)) . ':';
        $first = new StoredTotals();
        $manager->loadObject($first, $prefix);
        self::assertSame([0, [], 'none'], [$first->placed, $first->items, $first->note], 'Nothing is stored yet');
        $first->placed = 2;
        $first->items[] = ['name' => 'book'];
        $first->note = null;
        $manager->saveObject($first, $prefix);

        $second = new StoredTotals();
        $third = new StoredTotals();
        $manager->loadObject($second, $prefix);
        $manager->loadObject($third, $prefix);
        self::assertSame([2, [['name' => 'book']]], [$second->placed, $second->items]);

        $second->placed = 3;
        $manager->saveObject($second, $prefix);
        $this->expectException(EtagConflict::class);
        $manager->saveObject($third, $prefix);
    }
}
