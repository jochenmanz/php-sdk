<?php

declare(strict_types=1);

namespace Dapr\Tests\Fixtures\Symfony;

final class SymfonyAppPageController
{
    public function __invoke(string $page): \Symfony\Component\HttpFoundation\Response
    {
        return new \Symfony\Component\HttpFoundation\Response("app page {$page}");
    }
}
