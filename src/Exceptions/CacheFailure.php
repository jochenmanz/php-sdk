<?php

declare(strict_types=1);

namespace Dapr\Exceptions;

/**
 * The file-based actor cache could not read, write or remove its files, or refused an unsafe path such as a symlink.
 * The cache only holds copies of the actor's state, so the actor's own state is intact; the failed call can be retried
 * once the cause (permissions, a full disk, an obstructed directory) is fixed.
 */
class CacheFailure extends \RuntimeException implements DaprThrowable {}
