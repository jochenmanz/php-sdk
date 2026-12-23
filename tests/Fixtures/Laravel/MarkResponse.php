<?php

declare(strict_types=1);

namespace Dapr\Tests\Fixtures\Laravel;

use Closure;
use Illuminate\Http\Request;

final class MarkResponse
{
    public function handle(Request $request, Closure $next): mixed
    {
        $response = $next($request);
        $response->headers->set('X-Marked', 'yes');

        return $response;
    }
}
