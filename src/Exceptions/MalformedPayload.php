<?php

declare(strict_types=1);

namespace Dapr\Exceptions;

/**
 * The callback payload cannot be hydrated into the class passed to `dataAs()`.
 * Uncaught in an invocation callback, this produces an HTTP `400` response.
 */
final class MalformedPayload extends \RuntimeException implements DaprThrowable {}
