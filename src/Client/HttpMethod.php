<?php

declare(strict_types=1);

namespace Dapr\Client;

/**
 * The HTTP method of a service invocation; the invocation methods also take the name as a string.
 */
enum HttpMethod: string
{
    case Get = 'GET';
    case Post = 'POST';
    case Put = 'PUT';
    case Patch = 'PATCH';
    case Delete = 'DELETE';
    case Head = 'HEAD';
    case Options = 'OPTIONS';
}
