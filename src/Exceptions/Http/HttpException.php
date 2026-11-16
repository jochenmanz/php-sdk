<?php

declare(strict_types=1);

namespace Dapr\Exceptions\Http;

use Exception;

class HttpException extends Exception implements \Dapr\Exceptions\DaprThrowable {}
