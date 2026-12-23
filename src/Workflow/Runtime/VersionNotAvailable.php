<?php

declare(strict_types=1);

namespace Dapr\Workflow\Runtime;

/**
 * The registry has the workflow, but not the version that an instance started with.
 *
 * @internal
 */
final class VersionNotAvailable extends RegistryException {}
