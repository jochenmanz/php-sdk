<?php

declare(strict_types=1);

namespace Dapr\Exceptions;

/**
 * The file-based actor cache failed to read, write, or delete a file, or rejected an unsafe path (such as a symlink).
 * Because the cache holds only copies of actor state, the authoritative state remains intact; retry once the
 * underlying issue (permissions, disk space, or obstructed path) is resolved.
 */
final class CacheFailure extends \RuntimeException implements DaprThrowable {}
