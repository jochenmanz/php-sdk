<?php

declare(strict_types=1);

namespace Dapr\AppCallback;

/**
 * Registry of the callbacks an app handles beyond actors: topics, input bindings and jobs.
 *
 * Registration is plain PHP: interface implementations, closures, or string identifiers that a
 * {@see HandlerResolver} turns into handlers on first dispatch. There is no container, scanning or framework type.
 * The topic, binding and job registrations are added by the work that serves those callbacks.
 */
final class AppCallbacks {}
