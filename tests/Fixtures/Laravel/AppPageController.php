<?php

declare(strict_types=1);

namespace Dapr\Tests\Fixtures\Laravel;

/** An application controller that would shadow some of the Dapr routes if its route came first; cacheable, unlike a closure. */
final class AppPageController
{
    public function __invoke(string $page): string
    {
        return "app page {$page}";
    }
}
