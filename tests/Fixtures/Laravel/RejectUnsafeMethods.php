<?php

declare(strict_types=1);

namespace Dapr\Tests\Fixtures\Laravel;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class RejectUnsafeMethods
{
    public function handle(Request $request, Closure $next): mixed
    {
        return $request->isMethodSafe() ? $next($request) : new Response('csrf', 419);
    }
}
